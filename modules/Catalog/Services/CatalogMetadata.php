<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use DateTimeImmutable;
use Modules\Catalog\Repositories\CollectionRepository;
use Modules\Catalog\Repositories\TitleMetadataRepository;

/**
 * What a metadata source may ask the catalog and write to it. Identity (the
 * recognized name and year, and the links to files) is never changed here, and
 * locked fields are kept. It trusts its caller: jobs and the command line.
 */
class CatalogMetadata
{
    /** A lookup that gave unusable answers, or a refresh that did not work, is tried again after this. */
    private const RETRY_AFTER_HOURS = 24;

    public function __construct(
        private readonly TitleMetadataRepository $titles,
        private readonly CollectionRepository $collections,
    ) {
    }

    /**
     * Every movie and show with the record numbers stored for it (TMDB, and IMDb and TVDB of its
     * NFO files), for matching another server's watch history (ADM-10). Nothing is asked of TMDB.
     *
     * @return list<array{id: int, kind: TitleKind, name: string, tmdb: ?int, imdb: ?string, tvdb: ?int}>
     */
    public function recordIds(): array
    {
        return $this->titles->recordIds();
    }

    /**
     * Movies and shows with files that wait for a lookup, those tried longest
     * ago first. A title a person locked without choosing a record is left alone.
     *
     * @param int|null $staleAfterDays also matched ones fetched longer ago than this
     *
     * @return list<MetadataTarget>
     */
    public function pending(int $limit, ?int $staleAfterDays = null): array
    {
        return $this->titles->pending(self::RETRY_AFTER_HOURS, $limit, $staleAfterDays);
    }

    /**
     * Seasons of matched shows that have files, where the season or one of
     * those episodes has not been looked up yet.
     *
     * @param int|null $staleAfterDays also seasons holding something fetched longer ago than this
     *
     * @return list<SeasonTarget>
     */
    public function pendingSeasons(int $limit, ?int $staleAfterDays = null): array
    {
        return $this->titles->pendingSeasons(self::RETRY_AFTER_HOURS, $limit, $staleAfterDays);
    }

    public function hasPending(?int $staleAfterDays = null): bool
    {
        return $this->pending(1, $staleAfterDays) !== [] || $this->pendingSeasons(1, $staleAfterDays) !== []
            || $this->pendingCollections(1, $staleAfterDays) !== [];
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

    /**
     * Drops what is held about a title whose record the source no longer has. A
     * record a person chose stays chosen. Call inside a transaction.
     *
     * @return list<int> ids of the titles concerned; none when the title changed meanwhile
     */
    public function discard(MetadataTarget $target): array
    {
        return $this->titles->claim($target, MetadataState::Pending)
            ? $this->titles->forget($target->id, keepChoice: true)
            : [];
    }

    /**
     * Drops everything fetched longer ago than this (MET-04). Identity, links to
     * files, locked fields and records a person chose stay. Call inside a
     * transaction.
     *
     * @return list<int> ids of the titles concerned
     */
    public function expire(int $days): array
    {
        $done = [];

        foreach ($this->titles->fetchedBefore($days) as $title) {
            if (! isset($done[$title['id']])) {
                $done += array_fill_keys($this->titles->forget($title['id'], keepChoice: true, below: $title['whole']), true);
            }
        }

        return array_keys($done);
    }

    /**
     * Puts titles back in line whose unsuccessful lookup is this old.
     *
     * @return int number of titles
     */
    public function retryUnmatchedOlderThan(int $days): int
    {
        return $this->titles->resetUnmatchedBefore($days);
    }

    /**
     * Puts those of these titles back in line that wait for a person, for
     * example because what they were to choose from is gone.
     *
     * @param list<int> $titleIds
     */
    public function lookUpAgain(array $titleIds): void
    {
        $this->titles->resetUnmatched($titleIds);
    }

    /**
     * Notes a lookup that could not be made, so that other titles are tried first.
     *
     * @param bool $keepRequest false when a refresh a person asked for was answered
     */
    public function postpone(int $titleId, bool $keepRequest = true): void
    {
        $this->titles->touch($titleId, $keepRequest);
    }

    /**
     * Has a movie or show looked up again, whatever its age (a person asked for
     * it). What is stored stays visible until the new answer is there. A title
     * a person decided to keep without a record is left alone.
     *
     * @return bool false when there is nothing to look up
     */
    public function requestRefresh(int $titleId): bool
    {
        return $this->titles->requestRefresh($titleId);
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

        $this->titles->touch($season->id, false);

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

    /** @return array<int, list<int>> the files of each episode whose metadata is current, in playing order */
    public function episodeFiles(): array
    {
        return $this->titles->episodeFiles();
    }

    /**
     * Says which collection a movie belongs to, or none. Call inside a
     * transaction, with what is written about the movie.
     *
     * @return int|null the collection, which is created or renamed as the source says
     */
    public function placeInCollection(int $movieId, ?int $tmdbId, string $name, DateTimeImmutable $fetchedAt): ?int
    {
        $id = $tmdbId === null || trim($name) === '' ? null : $this->collections->upsert($tmdbId, trim($name), $fetchedAt);
        $this->collections->link($movieId, $id);

        return $id;
    }

    /** The movie leaves its collection, for example because nothing is known about it any more. */
    public function removeFromCollection(int $movieId): void
    {
        $this->collections->link($movieId, null);
    }

    /**
     * Collections whose own record is not fetched yet or is getting old.
     *
     * @return list<CollectionTarget>
     */
    public function pendingCollections(int $limit, ?int $refreshAfterDays): array
    {
        return $this->collections->pendingDetails(self::RETRY_AFTER_HOURS, $refreshAfterDays, $limit);
    }

    /**
     * @param list<array{tmdb_id: int, name: string, release_date: string|null}> $parts the movies the collection is made of
     *
     * @return bool false when the collection is gone meanwhile
     */
    public function saveCollection(int $id, string $name, ?string $overview, DateTimeImmutable $fetchedAt, array $parts = []): bool
    {
        return $this->collections->saveDetails($id, $name, $overview, $fetchedAt, $parts);
    }

    /**
     * Has the matched movies or shows that are these records looked up again (their record
     * changed at the source).
     *
     * @param list<int> $tmdbIds
     *
     * @return int how many titles will be looked up
     */
    public function refreshRecords(TitleKind $kind, array $tmdbIds): int
    {
        return $this->titles->requestRefreshOfRecords($kind, $tmdbIds);
    }

    /**
     * Every matched movie or show, in any library, that is one of these records. Whether the
     * reader may see them is the caller's filter.
     *
     * @param list<int> $tmdbIds
     *
     * @return list<int> title ids
     */
    public function titlesOfRecords(TitleKind $kind, array $tmdbIds): array
    {
        return $this->titles->allOfRecords($kind, array_values(array_unique($tmdbIds)));
    }

    /**
     * The minimum ages (PRO-05) of the matched movies or shows, in any library, that are these
     * records: one for each title, null for an unrated one.
     *
     * @param list<int> $tmdbIds
     *
     * @return array<int, list<int|null>> by TMDB id; a record no title is one of is absent
     */
    public function ratingAgesOfRecords(TitleKind $kind, array $tmdbIds): array
    {
        $found = [];

        foreach ($this->titles->ratingAgesOfRecords($kind, array_values(array_unique($tmdbIds))) as $row) {
            $found[(int) $row['tmdb_id']][] = $row['rating_age'] === null ? null : (int) $row['rating_age'];
        }

        return $found;
    }

    /**
     * @param list<int> $tmdbIds
     *
     * @return array<int, int> title id by TMDB id, for the records a matched movie or show here is
     */
    public function ofRecords(TitleKind $kind, array $tmdbIds): array
    {
        return $this->titles->ofRecords($kind, $tmdbIds);
    }

    /** Notes a lookup that gave nothing, so that it is not repeated at once. */
    public function postponeCollection(int $id): void
    {
        $this->collections->touchDetails($id);
    }

    /**
     * Collections no movie belongs to, and those fetched longer ago than this
     * (MET-04). Call inside a transaction.
     *
     * @return list<int> ids, still to be passed to deleteCollections()
     */
    public function staleCollections(int $days): array
    {
        return $this->collections->unusedOrOlderThan($days);
    }

    /**
     * @param list<int> $ids
     */
    public function deleteCollections(array $ids): void
    {
        $this->collections->delete($ids);
    }
}
