<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Catalog\Repositories\CollectionRepository;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;

/**
 * Collections an account may browse (BRW-08): those with at least one movie that
 * has a file, in a library the account may see (LIB-11, LIB-13). Of a collection
 * only those movies are shown.
 */
class CatalogCollections
{
    public const PAGE_SIZE = 60;

    private const MAX_SEARCH = 100;

    public function __construct(
        private readonly CollectionRepository $collections,
        private readonly VisibleScope $scope,
    ) {
    }

    /**
     * @param string $text part of a name, typos and accents forgiven; empty for all
     * @param int    $page from 1; a page outside the list gives the nearest one
     */
    public function page(Actor $actor, string $text, int $page = 1, int $perPage = self::PAGE_SIZE): CollectionListing
    {
        $libraries = $this->libraryIds($actor);
        $key       = $this->key($text);
        $total     = $this->collections->count($libraries, $key);
        $pages     = max(1, (int) ceil($total / $perPage));
        $page      = max(1, min($page, $pages));

        return new CollectionListing(
            $this->entries($this->collections->page($libraries, $key, $perPage, ($page - 1) * $perPage), $libraries),
            $total,
            $page,
            $pages,
        );
    }

    /**
     * @return list<CollectionEntry> closest first
     */
    public function search(Actor $actor, string $text, int $limit, bool $typos = true): array
    {
        $libraries = $this->libraryIds($actor);

        return $this->entries($this->collections->search($libraries, $this->key($text), $limit, $typos), $libraries);
    }

    /**
     * @return CollectionEntry|null null also for a collection none of whose movies the account may see
     */
    public function find(Actor $actor, int $collectionId): ?CollectionEntry
    {
        $libraries  = $this->libraryIds($actor);
        $collection = $this->collections->find($collectionId, $libraries);

        return $collection === null ? null : $this->entries([$collection], $libraries)[0];
    }

    /**
     * The movies of a collection, in release order.
     *
     * @return list<Title>
     */
    public function movies(Actor $actor, int $collectionId): array
    {
        return $this->collections->movies([$collectionId], $this->libraryIds($actor))[$collectionId] ?? [];
    }

    /**
     * The released movies TMDB lists in a collection that no library has a present file of.
     *
     * @return list<array{name: string, release_date: string}> earliest first
     */
    public function missingParts(int $collectionId, ?\DateTimeImmutable $now = null): array
    {
        return array_map(
            static fn (array $part): array => ['name' => $part['name'], 'release_date' => $part['release_date']],
            $this->missingPartRecords($collectionId, $now),
        );
    }

    /**
     * The same, with TMDB's id of each part.
     *
     * @return list<array{name: string, release_date: string, tmdb_id: int}> earliest first
     */
    public function missingPartRecords(int $collectionId, ?\DateTimeImmutable $now = null): array
    {
        return $this->collections->missingParts($collectionId, ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'));
    }

    /** The collection a movie that find() of the catalog returned belongs to. */
    public function ofMovie(Title $movie): ?Collection
    {
        return $this->collections->ofTitle($movie->id);
    }

    /**
     * @param list<Collection> $found
     * @param list<int>        $libraries
     *
     * @return list<CollectionEntry>
     */
    private function entries(array $found, array $libraries): array
    {
        $movies = $this->collections->movies(array_map(static fn (Collection $c): int => $c->id, $found), $libraries);

        return array_map(
            static fn (Collection $c): CollectionEntry => new CollectionEntry(
                $c,
                array_map(static fn (Title $t): int => $t->id, $movies[$c->id] ?? []),
            ),
            $found,
        );
    }

    private function key(string $text): string
    {
        $text = trim(mb_substr($text, 0, self::MAX_SEARCH));

        return $text === '' ? '' : TitleKey::of($text);
    }

    /**
     * @return list<int>
     */
    private function libraryIds(Actor $actor): array
    {
        return $this->scope->of($actor);
    }
}
