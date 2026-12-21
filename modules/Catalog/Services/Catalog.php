<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Catalog\Repositories\TitleRepository;
use Modules\Library\Services\Actor;
use Modules\Library\Services\AgeLimit;
use Modules\Library\Services\FileMatching;
use Modules\Catalog\Support\Scope;
use Modules\Library\Services\LibraryAccess;

/**
 * What an account may browse: only titles of libraries it may see (LIB-11, LIB-13), within its
 * age limit (PRO-05).
 */
class Catalog
{
    public function __construct(
        private readonly TitleRepository $titles,
        private readonly LibraryAccess $access,
        private readonly FileMatching $files,
        private readonly VisibleScope $scope,
    ) {
    }

    /**
     * @return Title|null null also for one in a library the account may not see
     */
    public function find(Actor $actor, int $titleId): ?Title
    {
        $title = $this->titles->find($titleId);
        $top   = $title === null ? null : $this->top($title);

        if ($top === null) {
            return null;
        }

        $scope = $this->scope->of($actor, enabledOnly: false);
        // Episodes and seasons have the rating of their show.
        $rated = Scope::limitOf($scope)?->allows($top->ratingAge) ?? true;

        return $rated && (Scope::hasLibrary($scope, $top->libraryId) || Scope::hasTitle($scope, $top->id)) ? $title : null;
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
     * Many titles at once, as find() decides what the account may see.
     *
     * @param list<int> $titleIds
     *
     * @return array<int, TitleContext> by title id; those not visible are absent
     */
    public function contexts(Actor $actor, array $titleIds): array
    {
        $found = $this->titles->withTop($titleIds);

        if ($found === []) {
            return [];
        }

        $libraries = [];

        foreach ($this->access->visible($actor) as $library) {
            $libraries[$library->id] = $library->enabled;
        }

        $granted  = $this->scope->granted($actor);
        $limit    = $this->scope->ageLimit($actor);
        $contexts = [];

        foreach ($found as $id => [$title, $top]) {
            if ($limit !== null && ! $limit->allows($top->ratingAge)) {
                // Above the account's age limit (PRO-05); episodes have the rating of their show.
                continue;
            }

            if (isset($libraries[$top->libraryId])) {
                $contexts[$id] = new TitleContext($title, $top, $libraries[$top->libraryId]);
            } elseif (isset($granted[$top->id])) {
                // Granted on its own, and granted() only holds titles of enabled libraries.
                $contexts[$id] = new TitleContext($title, $top, true);
            }
        }

        return $contexts;
    }

    /** The highest age rating the account may see (PRO-05); null for none. */
    public function ageLimit(Actor $actor): ?AgeLimit
    {
        return $this->scope->ageLimit($actor);
    }

    /**
     * Every title the account may see, for another module's statement.
     *
     * @return TitleSubquery|null null when the account sees no library
     */
    public function visibleIds(Actor $actor): ?TitleSubquery
    {
        $scope = $this->scope->of($actor);

        return $scope === [] ? null : $this->titles->idsIn($scope);
    }

    /**
     * Movies and episodes a library gained at or after a moment, oldest first. It trusts its
     * caller: who may hear of them is decided by find() and visibleIds().
     *
     * @param string $since UTC, `Y-m-d H:i:s`
     *
     * @return list<array{id: int, kind: string, added_at: string}>
     */
    public function addedSince(int $libraryId, string $since): array
    {
        return $this->titles->addedSince($libraryId, $since);
    }

    /**
     * @param list<int> $showIds shows the account may see
     *
     * @return array<int, list<Title>> every episode of each show, with or without a file
     */
    public function episodesOf(array $showIds): array
    {
        return $this->titles->episodes($showIds);
    }

    /**
     * Which movie or show each title belongs to, itself for those. It trusts its
     * caller: nothing about visibility is decided here.
     *
     * @param list<int> $titleIds
     *
     * @return array<int, array{top: int, kind: TitleKind}> by title id; unknown ids are absent
     */
    public function placesOf(array $titleIds): array
    {
        return $this->titles->places($titleIds);
    }

    /**
     * Every episode of some shows in brief, for deriving their state. It trusts
     * its caller.
     *
     * @param list<int> $showIds
     *
     * @return list<array{id: int, show: int, season: int, episode: int, filed: bool}> filed: a file is linked
     */
    public function episodeOutline(array $showIds): array
    {
        return $this->titles->outline($showIds);
    }

    /**
     * Whether any file is linked to a movie, or to an episode of a show. It
     * trusts its caller.
     */
    public function hasFiles(int $topId): bool
    {
        return $this->titles->hasFiles($topId);
    }

    /**
     * @return array<int, int> title id of each season of a show that find() returned, by season number
     */
    public function seasonIds(Title $show): array
    {
        return $this->titles->seasonIds($show->id);
    }

    /**
     * The movies or episodes a media file plays. It trusts its caller: who may
     * play the file is decided by Playback.
     *
     * @return list<PlayedTitle>
     */
    public function playedBy(int $mediaFileId): array
    {
        $links = $this->titles->partsOfFile($mediaFileId);

        if ($links === []) {
            return [];
        }

        $duration = ($this->files->summaries([$mediaFileId])[$mediaFileId] ?? null)?->durationMs;

        return array_map(
            static fn (array $link): PlayedTitle => new PlayedTitle($link['title_id'], $duration, $link['next_file_id']),
            $links,
        );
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
     * @param list<int> $titleIds movies and episodes the account may see
     *
     * @return array<int, list<TitleFile>> every linked file, present or not; titles without one are absent
     */
    public function filesByTitle(array $titleIds): array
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
}
