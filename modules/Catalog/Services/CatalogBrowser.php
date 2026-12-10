<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Catalog\Repositories\BrowseRepository;
use Modules\Library\Recognition\LibraryKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryAccess;

/**
 * Lists and search (BRW-01, BRW-03, BRW-04): always limited to the libraries the
 * account may see (LIB-11, LIB-13).
 */
class CatalogBrowser
{
    public const PAGE_SIZE = 60;

    private const MAX_SEARCH = 100;

    public function __construct(
        private readonly BrowseRepository $titles,
        private readonly LibraryAccess $access,
    ) {
    }

    /**
     * @param int $page from 1; a page outside the list gives the nearest one
     */
    public function page(Actor $actor, BrowseQuery $query, int $page = 1, int $perPage = self::PAGE_SIZE): TitleListing
    {
        $libraries = $this->libraryIds($actor, $query);
        $total     = $this->titles->count($query, $libraries);
        $pages     = max(1, (int) ceil($total / $perPage));
        $page      = max(1, min($page, $pages));

        return new TitleListing($this->titles->page($query, $libraries, $perPage, ($page - 1) * $perPage), $total, $page, $pages);
    }

    /**
     * The first titles of a list, without counting it.
     *
     * @return list<Title>
     */
    public function first(Actor $actor, BrowseQuery $query, int $limit): array
    {
        return $this->titles->page($query, $this->libraryIds($actor, $query), $limit, 0);
    }

    /**
     * @return list<int> ids of everything the query matches, in random order
     */
    public function shuffled(Actor $actor, BrowseQuery $query): array
    {
        return $this->titles->shuffled($query, $this->libraryIds($actor, $query));
    }

    /**
     * Every movie or show of this kind the account may see whose metadata is
     * current, for another module's statement.
     *
     * @return TitleSubquery|null null when the account sees no library
     */
    public function matchedIds(Actor $actor, TitleKind $kind): ?TitleSubquery
    {
        $query     = new BrowseQuery([$kind]);
        $libraries = $this->libraryIds($actor, $query);

        return $libraries === [] ? null : $this->titles->matchedIds($query, $libraries);
    }

    /**
     * @return array{resolutions: list<string>, audio: list<string>, subtitles: list<string>}
     *               what the files of the visible libraries hold (BRW-05)
     */
    public function streamChoices(Actor $actor, TitleKind $kind): array
    {
        return $this->titles->streamChoices($kind, $this->libraryIds($actor, new BrowseQuery([$kind])));
    }

    /**
     * @return list<int> newest first
     */
    public function years(Actor $actor, TitleKind $kind): array
    {
        return $this->titles->years($kind, $this->libraryIds($actor, new BrowseQuery([$kind])));
    }

    /**
     * @return list<Library> the visible libraries that hold movies or shows
     */
    public function libraries(Actor $actor, TitleKind $kind): array
    {
        $holds = $kind === TitleKind::Movie ? LibraryKind::Movies : LibraryKind::Shows;

        return array_values(array_filter(
            $this->access->visible($actor),
            static fn (Library $l): bool => $l->kind === $holds || $l->kind === LibraryKind::Mixed,
        ));
    }

    /**
     * Titles meant by a typed text, by name or original name (BRW-01).
     */
    public function search(Actor $actor, string $text, int $limit, int $episodeLimit): SearchHits
    {
        $text      = trim(mb_substr($text, 0, self::MAX_SEARCH));
        $key       = $text === '' ? '' : TitleKey::of($text);
        $libraries = $this->libraryIds($actor, new BrowseQuery([TitleKind::Movie, TitleKind::Show]));

        return new SearchHits(
            $this->titles->search(TitleKind::Movie, $libraries, $key, $limit),
            $this->titles->search(TitleKind::Show, $libraries, $key, $limit),
            $this->titles->searchEpisodes($libraries, $key, $episodeLimit),
        );
    }

    /**
     * @return list<int>
     */
    private function libraryIds(Actor $actor, BrowseQuery $query): array
    {
        $ids = [];

        foreach ($this->access->visible($actor) as $library) {
            if (($query->libraryId === null || $library->id === $query->libraryId) && (! $query->enabledOnly || $library->enabled)) {
                $ids[] = $library->id;
            }
        }

        return $ids;
    }
}
