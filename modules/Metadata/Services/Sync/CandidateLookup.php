<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Sync;

use CodeIgniter\I18n\Time;
use Modules\Jobs\Services\JobQueue;
use Modules\Metadata\Data\CandidateRecord;
use Modules\Metadata\Data\Genre;
use Modules\Metadata\Data\MovieDetails;
use Modules\Metadata\Data\TitleKind;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Jobs\FetchCandidateJob;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\MetadataProvider;
use Psr\Log\LoggerInterface;

/**
 * The own record of a movie or show the server does not have: its IMDb id, its content rating and
 * what TMDB recommends beside it. Asked for a title a profile liked or wants, a missing part of a
 * collection, or one that may be suggested to a member with an age limit (PRO-05), never for
 * every candidate: one request each.
 */
class CandidateLookup
{
    private const KINDS = ['movie', 'show'];

    /** Longer texts are cut, as for titles. */
    private const MAX_TEXT = 4000;

    public function __construct(
        private readonly MetadataProvider $provider,
        private readonly MetadataRepository $metadata,
        private readonly JobQueue $queue,
        private readonly LoggerInterface $logger,
        private readonly int $refreshAfterDays,
        private readonly bool $configured,
    ) {
    }

    /**
     * Queues the lookup of a title whose own record is missing or getting old. Nothing is asked
     * of TMDB here.
     *
     * @param string|null $name   for a title not known yet (a missing part of a collection)
     * @param bool        $create also without a name: for a title a profile already marked or wants,
     *                            whose record expired
     *
     * @return bool whether a lookup was queued now; false when one is queued already or nothing is due
     */
    public function request(string $kind, int $tmdbId, ?string $name = null, bool $create = false): bool
    {
        if (! $this->configured || ! in_array($kind, self::KINDS, true) || $tmdbId < 1) {
            return false;
        }

        if ($this->metadata->candidate($kind, $tmdbId) === null) {
            $name = trim((string) $name);

            if ($name === '' && ! $create) {
                return false;
            }

            $this->metadata->insertCandidateName($kind, $tmdbId, mb_substr($name, 0, 500), Time::now('UTC'));
        }

        if (! $this->metadata->candidateToFetch($kind, $tmdbId, $this->refreshAfterDays)) {
            return false;
        }

        return $this->queue->push(
            FetchCandidateJob::TYPE,
            ['kind' => $kind, 'tmdb_id' => $tmdbId],
            dedupeKey: FetchCandidateJob::TYPE . ':' . $kind . ':' . $tmdbId,
        )->created;
    }

    /**
     * @throws MetadataException when TMDB cannot be asked now
     */
    public function fetch(string $kind, int $tmdbId): void
    {
        if (! in_array($kind, self::KINDS, true) || ! $this->metadata->candidateToFetch($kind, $tmdbId, $this->refreshAfterDays)) {
            return;
        }

        try {
            $details = $kind === 'movie' ? $this->provider->movie($tmdbId) : $this->provider->show($tmdbId);
        } catch (NotFoundException | InvalidResponseException $e) {
            $this->logger->warning("The record of {$kind} {$tmdbId} is not available: {$e->getMessage()}");
            $this->metadata->candidateAttempted($kind, $tmdbId);

            return;
        }

        $extras = $details->extras;
        $record = new CandidateRecord(
            TitleKind::from($kind),
            $tmdbId,
            mb_substr($details->name, 0, 500),
            $details instanceof MovieDetails ? $details->releaseDate : $details->firstAirDate,
            $details->posterPath,
            $details->overview === null ? null : mb_substr($details->overview, 0, self::MAX_TEXT),
            array_map(static fn (Genre $genre): int => $genre->id, $details->genres),
            $details->rating,
            $extras->votes,
            $extras->originalLanguage,
        );

        $this->metadata->transaction(function () use ($record, $extras, $details): void {
            $this->metadata->saveFullCandidate($record, $extras->imdbId, $extras->recommendations, $details->fetchedAt, $details->contentRating, $details->ratingCountry);
            $this->metadata->saveCandidates($extras->candidates, $details->fetchedAt);
        });
    }
}
