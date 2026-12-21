<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\ListService;
use Modules\Activity\Services\NextUp;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\TasteMarks;
use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\CatalogCollections;
use Modules\Catalog\Services\ExpectedEpisodes;
use Modules\Catalog\Services\MetadataState;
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

    /** Recommended titles shown on a page. */
    private const SIMILAR = 12;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
        private readonly TitleFacts $facts,
        private readonly ViewingService $viewing,
        private readonly NextUp $nextUp,
        private readonly FileMatching $files,
        private readonly CatalogCollections $collections,
        private readonly ?ExpectedEpisodes $expected = null,
        private readonly ?CatalogBrowser $browser = null,
        private readonly ?Cards $cards = null,
        private readonly ?ListService $lists = null,
        private readonly ?TasteMarks $taste = null,
    ) {
    }

    /**
     * Movies or shows on this server that TMDB recommends beside this one and the account may
     * see, the closest first.
     *
     * @return list<Card>
     */
    private function similar(Actor $actor, int $profileId, Title $title): array
    {
        $ids = array_slice($this->facts->recommendedFor($title->id, $title->kind), 0, self::SIMILAR);

        if ($ids === [] || $this->browser === null || $this->cards === null) {
            return [];
        }

        $cards = [];

        foreach ($this->cards->of($actor, $profileId, $this->browser->first($actor, new BrowseQuery([$title->kind], onlyIds: $ids), self::SIMILAR)) as $card) {
            $cards[$card->id] = $card;
        }

        return array_values(array_filter(array_map(static fn (int $id): ?Card => $cards[$id] ?? null, $ids)));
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
            'similar'    => $this->similar($actor, $profileId, $movie),
            'files'      => $files,
            'enabled'    => $this->enabled($actor, $movie->id),
            'state'      => $state,
            'durationMs' => $length ?? $main->file->durationMs,
            'resolution' => $sizes[$main->file->id] ?? null,
            'collection' => $this->collections->ofMovie($movie),
        ];
    }

    /**
     * Newest first: whoever follows a show looks for what was added last. The
     * latest season comes first and opens by default, specials last.
     *
     * @param int|null $season the season asked for; otherwise the latest one
     *
     * @return array<string, mixed>|null null when no episode has a file; `missing` holds the aired
     *                                   episodes of the season without a file, by number
     */
    public function show(Actor $actor, int $profileId, Title $show, ?int $season): ?array
    {
        $overview = $this->overview($actor, $profileId, $show);

        if ($overview === null) {
            return null;
        }

        $number = $season !== null && in_array($season, $overview['numbers'], true) ? $season : $overview['numbers'][0];
        $found  = $this->episodes($actor, $profileId, $show, $number);

        if ($found === null) {
            return null;
        }

        $found['episodes'] = array_reverse($found['episodes']);

        return $overview + $found + [
            'missing'     => $this->expected?->missingOf($show->id)[$number] ?? [],
            'season'      => $number,
            'seasonState' => $this->viewing->state($actor, $profileId, $found['seasonId']),
        ];
    }

    /**
     * What a show is, without the episodes of any season.
     *
     * @return array<string, mixed>|null as common(), with `enabled`, `numbers` (of the seasons, newest
     *                                   first, specials last), `state` and `next`; null when no episode has a file
     */
    public function overview(Actor $actor, int $profileId, Title $show): ?array
    {
        $seasons = $this->catalog->seasonsOf($show);

        if ($seasons === []) {
            return null;
        }

        // Season 0 holds the specials, so descending numbers leave it last.
        $numbers = array_keys($seasons);
        rsort($numbers);

        return $this->common($profileId, $show) + [
            'similar' => $this->similar($actor, $profileId, $show),
            'enabled' => $this->enabled($actor, $show->id),
            'numbers' => $numbers,
            'state'   => $this->viewing->state($actor, $profileId, $show->id),
            'next'    => $this->nextUp->upNext($actor, $profileId, $show->id),
        ];
    }

    /**
     * One season of a show, the first episode first.
     *
     * @return array{
     *     seasonId: int,
     *     enabled: bool,
     *     episodes: list<array{episode: Title, files: list<TitleFile>}>,
     *     progress: array<int, Progress>,
     *     play: array<int, int>,
     *     stills: array<int, string>,
     *     translated: array<int, array{name: string|null, overview: string|null, tagline: string|null}>
     * }|null null for a season without files; `play` holds the file each episode that can be played now plays
     */
    public function episodes(Actor $actor, int $profileId, Title $show, int $season): ?array
    {
        $episodes = $this->catalog->seasonsOf($show)[$season] ?? null;

        if ($episodes === null) {
            return null;
        }

        $ids     = array_map(static fn (array $row): int => $row['episode']->id, $episodes);
        $enabled = $this->enabled($actor, $show->id);
        $last    = $this->viewing->lastFiles($profileId, $ids);
        $play    = [];

        foreach ($enabled ? $episodes : [] as ['episode' => $episode, 'files' => $entries]) {
            foreach ($entries as $entry) {
                if ($entry->file->status === 'present' && (! isset($play[$episode->id]) || $entry->file->id === ($last[$episode->id] ?? null))) {
                    $play[$episode->id] = $entry->file->id;
                }
            }
        }

        return [
            'seasonId' => $this->catalog->seasonIds($show)[$season],
            'enabled'  => $enabled,
            'episodes' => $episodes,
            'progress' => $this->viewing->progressOf($profileId, $ids),
            'play'     => $play,
            'stills'   => $this->artwork->urls($ids, Artwork::STILL),
            // Names and summaries in the reader's language, for the episodes TMDB has them of.
            'translated' => $this->facts->translations($ids, service('language')->getLocale()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function common(int $profileId, Title $title): array
    {
        $credits = $this->facts->creditsOf($title->id, self::CAST);

        return [
            'item'      => $title,
            'extras'    => $this->facts->extrasOf($title->id, service('language')->getLocale()),
            'poster'    => $this->artwork->urls([$title->id], Artwork::POSTER)[$title->id] ?? null,
            'backdrop'  => $this->artwork->urls([$title->id], Artwork::BACKDROP)[$title->id] ?? null,
            'logo'      => $this->artwork->urls([$title->id], Artwork::LOGO)[$title->id] ?? null,
            // The person's own lists, and which of them hold this title.
            'lists'     => $this->lists === null ? null : ['own' => $this->lists->ownLists($profileId), 'holding' => $this->lists->listsHolding($profileId, $title->id)],
            'genres'    => $this->facts->genresOf($title->id),
            'actors'    => array_slice($credits['actors'], 0, self::CAST),
            'directors' => array_values(array_unique($credits['directors'])),
            'isMovie'   => $title->kind === TitleKind::Movie,
            'taste'     => $this->taste($profileId, $title),
        ];
    }

    /**
     * Like and dislike are offered for a movie or show TMDB knows: the mark is kept by its id.
     *
     * @return array{offered: bool, mark: \Modules\Activity\Services\TitleMark|null}
     */
    private function taste(int $profileId, Title $title): array
    {
        if ($this->taste === null || ! self::markable($title)) {
            return ['offered' => false, 'mark' => null];
        }

        return ['offered' => true, 'mark' => $this->taste->titleMark($profileId, $title->kind->value, (int) $title->tmdbId)];
    }

    /** Whether a title can be liked or disliked: a movie or show matched to a TMDB record. */
    public static function markable(Title $title): bool
    {
        return in_array($title->kind, [TitleKind::Movie, TitleKind::Show], true)
            && $title->metadataState === MetadataState::Matched
            && $title->tmdbId !== null;
    }

    private function enabled(Actor $actor, int $titleId): bool
    {
        $context = $this->catalog->contexts($actor, [$titleId])[$titleId] ?? null;

        return $context !== null && $context->enabled;
    }
}
