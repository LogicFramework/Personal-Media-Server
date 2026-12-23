<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Sync;

use App\Support\Demo;
use Modules\Jobs\Services\JobQueue;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Jobs\FetchPersonJob;
use Modules\Metadata\Repositories\ImageRepository;
use Modules\Metadata\Repositories\MetadataRepository;
use Modules\Metadata\Services\MetadataProvider;
use Psr\Log\LoggerInterface;

/**
 * The record of a person (biography, dates, photograph). It is asked for when somebody opens
 * the page of that person, not for everyone credited: a library credits thousands of people
 * and few of their pages are ever opened.
 */
class PersonLookup
{
    public function __construct(
        private readonly MetadataProvider $provider,
        private readonly MetadataRepository $metadata,
        private readonly ImageRepository $images,
        private readonly JobQueue $queue,
        private readonly LoggerInterface $logger,
        private readonly int $refreshAfterDays,
        private readonly bool $configured,
    ) {
    }

    /**
     * Queues the lookup of a person whose record is missing or getting old. Called by a page;
     * nothing is asked of TMDB here. On the interactive queue: somebody is looking at the page and
     * waits for it (person-loading.js shows it as soon as it is there).
     *
     * @return bool whether a lookup is on its way: queued now, or already queued or running
     */
    public function request(int $personId): bool
    {
        if (Demo::on() || ! $this->configured || $this->metadata->personToFetch($personId, $this->refreshAfterDays) === null) {
            return false;
        }

        $this->queue->push(FetchPersonJob::TYPE, ['person_id' => $personId], queue: 'interactive', dedupeKey: FetchPersonJob::TYPE . ':' . $personId);

        return true;
    }

    /**
     * Queues the lookup of a person whose filmography is missing or old, for suggestions: on the
     * default queue, nobody waits for it.
     *
     * @return bool whether a lookup was queued now; false when one is queued already, nothing is due or the person is unknown
     */
    public function requestInBackground(int $personTmdbId): bool
    {
        $personId = $this->metadata->personOfRecord($personTmdbId);

        if (Demo::on() || ! $this->configured || $personId === null || $this->metadata->personToFetch($personId, $this->refreshAfterDays) === null) {
            return false;
        }

        return $this->queue->push(FetchPersonJob::TYPE, ['person_id' => $personId], dedupeKey: FetchPersonJob::TYPE . ':' . $personId)->created;
    }

    /**
     * @throws MetadataException when TMDB cannot be asked now
     */
    public function fetch(int $personId): void
    {
        $person = $this->metadata->personToFetch($personId, $this->refreshAfterDays);

        if ($person === null) {
            return;
        }

        try {
            $found = $this->provider->person($person['tmdb_id']);
        } catch (NotFoundException | InvalidResponseException $e) {
            $this->logger->warning("The record of person {$personId} is not available: {$e->getMessage()}");
            $this->metadata->personAttempted($personId);

            return;
        }

        $this->metadata->transaction(function () use ($personId, $found): void {
            $this->metadata->savePerson($personId, $found);
            $this->images->wantForPerson($personId, $found->profilePath);
        });
    }
}
