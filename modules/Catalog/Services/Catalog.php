<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Catalog\Repositories\TitleRepository;
use Modules\Library\Services\Actor;
use Modules\Library\Services\FileMatching;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryAccess;

/**
 * What an account may browse: only titles of libraries it may see (LIB-11, LIB-13).
 */
class Catalog
{
    public const PAGE_SIZE = 60;

    public function __construct(
        private readonly TitleRepository $titles,
        private readonly LibraryAccess $access,
        private readonly FileMatching $files,
    ) {
    }

    /**
     * @param TitleKind $kind movies or shows
     * @param int       $page from 1; a page outside the list gives the nearest one
     */
    public function list(Actor $actor, TitleKind $kind, int $page = 1): TitleListing
    {
        $libraries = $this->visibleLibraries($actor);
        $total     = $this->titles->count($kind, $libraries);
        $pages     = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page      = max(1, min($page, $pages));

        return new TitleListing(
            $this->titles->page($kind, $libraries, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE),
            $total,
            $page,
            $pages,
        );
    }

    /**
     * @return Title|null null also for one in a library the account may not see
     */
    public function find(Actor $actor, int $titleId): ?Title
    {
        $title = $this->titles->find($titleId);
        $top   = $title === null ? null : $this->top($title);

        return $top !== null && in_array($top->libraryId, $this->visibleLibraries($actor), true) ? $title : null;
    }

    /** The movie or show a title that find() returned belongs to; itself for those. */
    public function top(Title $title): ?Title
    {
        while ($title !== null && $title->parentId !== null) {
            $title = $this->titles->find($title->parentId);
        }

        return $title;
    }

    /**
     * @return list<TitleFile> of a movie that find() returned
     */
    public function filesOf(Title $movie): array
    {
        return $this->filesByTitle([$movie->id])[$movie->id] ?? [];
    }

    /**
     * @return array<int, list<array{episode: Title, files: list<TitleFile>}>>
     *               The episodes with files of a show that find() returned, by season
     *               number, specials last.
     */
    public function seasonsOf(Title $show): array
    {
        $episodes = $this->titles->episodesWithFiles($show->id);
        $files    = $this->filesByTitle(array_map(static fn (Title $t): int => $t->id, $episodes));
        $seasons  = [];

        foreach ($episodes as $episode) {
            $seasons[(int) $episode->seasonNumber][] = ['episode' => $episode, 'files' => $files[$episode->id] ?? []];
        }

        return $seasons;
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, list<TitleFile>>
     */
    private function filesByTitle(array $titleIds): array
    {
        $links     = $this->titles->files($titleIds);
        $summaries = $this->files->summaries(array_values(array_unique(array_column($links, 'media_file_id'))));
        $found     = [];

        foreach ($links as $link) {
            if (isset($summaries[$link['media_file_id']])) {
                $found[$link['title_id']][] = new TitleFile($summaries[$link['media_file_id']], $link['part_number'], $link['version_label']);
            }
        }

        return $found;
    }

    /**
     * @return list<int>
     */
    private function visibleLibraries(Actor $actor): array
    {
        return array_map(static fn (Library $library): int => $library->id, $this->access->visible($actor));
    }
}
