<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\ListService;
use Modules\Activity\Services\ProfileList;
use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogCollections;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleFile;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\FileMatching;
use Modules\Metadata\Services\TitleFacts;

/**
 * What the page of a movie or show holds. The title it is given must be one the
 * account may see.
 */
class TitlePages
{
    private const CAST = 18;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
        private readonly TitleFacts $facts,
        private readonly ViewingService $viewing,
        private readonly ListService $lists,
        private readonly FileMatching $files,
        private readonly CatalogCollections $collections,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when no file is linked to the movie, so that it has no page
     */
    public function movie(Actor $actor, int $profileId, Title $movie): ?array
    {
        $files = $this->catalog->filesOf($movie);

        if ($files === []) {
            return null;
        }

        $state  = $this->viewing->state($actor, $profileId, $movie->id);
        $sizes  = $this->files->resolutions(array_map(static fn (TitleFile $f): int => $f->file->id, $files));
        $main   = $files[0];
        $length = $state['duration_ms'] ?? $movie->runtimeMs;

        foreach ($files as $entry) {
            if ($entry->file->id === $state['media_file_id']) {
                $main = $entry;
            }
        }

        return $this->common($profileId, $movie) + [
            'files'      => $files,
            'enabled'    => $this->enabled($actor, $movie->id),
            'state'      => $state,
            'durationMs' => $length ?? $main->file->durationMs,
            'resolution' => $sizes[$main->file->id] ?? null,
            'collection' => $this->collections->ofMovie($movie),
        ];
    }

    /**
     * @param int|null $season the season asked for; otherwise the one the show goes on in
     *
     * @return array<string, mixed>|null null when no episode has a file
     */
    public function show(Actor $actor, int $profileId, Title $show, ?int $season): ?array
    {
        $seasons = $this->catalog->seasonsOf($show);

        if ($seasons === []) {
            return null;
        }

        $next = $this->viewing->upNext($actor, $profileId, $show->id);

        if ($season === null || ! isset($seasons[$season])) {
            $nextSeason = $next === null ? null : (int) $next['title']->seasonNumber;
            $season     = $nextSeason !== null && isset($seasons[$nextSeason]) ? $nextSeason : array_key_first($seasons);
        }

        $ids     = array_map(static fn (array $row): int => $row['episode']->id, $seasons[$season]);
        $enabled = $this->enabled($actor, $show->id);
        $last    = $this->viewing->lastFiles($profileId, $ids);
        $play    = [];

        foreach ($enabled ? $seasons[$season] : [] as ['episode' => $episode, 'files' => $entries]) {
            foreach ($entries as $entry) {
                if ($entry->file->status === 'present' && (! isset($play[$episode->id]) || $entry->file->id === ($last[$episode->id] ?? null))) {
                    $play[$episode->id] = $entry->file->id;
                }
            }
        }

        $seasonId = $this->catalog->seasonIds($show)[$season];

        return $this->common($profileId, $show) + [
            'enabled'     => $enabled,
            'numbers'     => array_keys($seasons),
            'season'      => $season,
            'seasonId'    => $seasonId,
            'episodes'    => $seasons[$season],
            'progress'    => $this->viewing->progressOf($profileId, $ids),
            'play'        => $play,
            'stills'      => $this->artwork->urls($ids, Artwork::STILL),
            'seasonState' => $this->viewing->state($actor, $profileId, $seasonId),
            'state'       => $this->viewing->state($actor, $profileId, $show->id),
            'next'        => $next,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function common(int $profileId, Title $title): array
    {
        $credits = $this->facts->creditsOf($title->id);

        return [
            'item'      => $title,
            'poster'    => $this->artwork->urls([$title->id], Artwork::POSTER)[$title->id] ?? null,
            'backdrop'  => $this->artwork->urls([$title->id], Artwork::BACKDROP)[$title->id] ?? null,
            'genres'    => $this->facts->genresOf($title->id),
            'actors'    => array_slice($credits['actors'], 0, self::CAST),
            'directors' => array_values(array_unique($credits['directors'])),
            'favorite'  => $this->lists->has($profileId, ProfileList::Favorites, $title->id),
            'listed'    => $this->lists->has($profileId, ProfileList::Watchlist, $title->id),
            'isMovie'   => $title->kind === TitleKind::Movie,
        ];
    }

    private function enabled(Actor $actor, int $titleId): bool
    {
        $context = $this->catalog->contexts($actor, [$titleId])[$titleId] ?? null;

        return $context !== null && $context->enabled;
    }
}
