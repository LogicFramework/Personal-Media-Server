<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use DateTimeImmutable;
use Modules\Catalog\Repositories\TitleMetadataRepository;

/**
 * What a metadata source may ask the catalog and write to it. Identity (the
 * recognized name and year, and the links to files) is never changed here, and
 * locked fields are kept. It trusts its caller: jobs and the command line.
 */
class CatalogMetadata
{
    /** A title whose lookup gave unusable answers is tried again after this. */
    private const RETRY_FAILED_AFTER_HOURS = 24;

    public function __construct(private readonly TitleMetadataRepository $titles)
    {
    }

    /**
     * Movies and shows with files that wait for a lookup, those tried longest
     * ago first. A title a person locked without choosing a record is left alone.
     *
     * @return list<MetadataTarget>
     */
    public function pending(int $limit): array
    {
        return $this->titles->pending(self::RETRY_FAILED_AFTER_HOURS, $limit);
    }

    /**
     * Seasons of matched shows that have files, where the season or one of
     * those episodes has not been looked up yet.
     *
     * @return list<SeasonTarget>
     */
    public function pendingSeasons(int $limit): array
    {
        return $this->titles->pendingSeasons($limit);
    }

    public function hasPending(): bool
    {
        return $this->pending(1) !== [] || $this->pendingSeasons(1) !== [];
    }

    /** Whether another movie or show of the library already is this record. */
    public function isTaken(MetadataTarget $target, int $tmdbId): bool
    {
        return $this->titles->isTaken($target->libraryId, $target->kind, $tmdbId, $target->id);
    }

    /**
     * Call inside a transaction when anything else is written with it.
     *
     * @return bool false when the title changed or disappeared since it was read
     */
    public function apply(MetadataTarget $target, TitleDetails $details): bool
    {
        if (! $this->titles->claim($target, MetadataState::Matched)) {
            return false;
        }

        $this->titles->write($target->id, $details);

        return true;
    }

    /**
     * Records the outcome of a lookup that applied nothing.
     *
     * @return bool false when the title changed or disappeared since it was read
     */
    public function settle(MetadataTarget $target, MetadataState $state): bool
    {
        return $this->titles->claim($target, $state);
    }

    /** Notes a lookup that could not be made, so that other titles are tried first. */
    public function postpone(int $titleId): void
    {
        $this->titles->touch($titleId);
    }

    /**
     * Writes a season and its episodes, and marks all of them as looked up,
     * those the source knows nothing about included.
     *
     * @param TitleDetails|null        $details  null when the source has no such season
     * @param array<int, TitleDetails> $episodes by episode number
     *
     * @return bool false when the show is no longer the record the season was asked of.
     *              Call inside a transaction.
     */
    public function applySeason(SeasonTarget $season, ?TitleDetails $details, array $episodes): bool
    {
        if (! $this->titles->lockShowOf($season->id, $season->showTmdbId)) {
            return false;
        }

        $nothing = new TitleDetails(new DateTimeImmutable());
        $this->titles->write($season->id, $details ?? $nothing);

        foreach ($season->episodes as $number => $id) {
            $this->titles->write($id, $episodes[$number] ?? $nothing);
        }

        return true;
    }

    /**
     * Movies and shows waiting for a person to choose a record (REC-05).
     *
     * @return list<Title>
     */
    public function reviewQueue(int $limit, int $offset = 0): array
    {
        return $this->titles->inStates([MetadataState::Review, MetadataState::None], $limit, $offset);
    }

    public function reviewCount(): int
    {
        return $this->titles->countInStates([MetadataState::Review, MetadataState::None]);
    }

    /**
     * Puts titles that were left for review, or failed, back in line.
     *
     * @return int number of titles
     */
    public function retryUnmatched(): int
    {
        return $this->titles->reset([MetadataState::Review, MetadataState::None, MetadataState::Failed]);
    }

    /**
     * @param list<int> $titleIds movies and shows, or titles below them
     *
     * @return list<int> those of them whose metadata is current
     */
    public function matched(array $titleIds): array
    {
        return $this->titles->matched($titleIds);
    }
}
