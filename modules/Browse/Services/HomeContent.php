<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;
use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\TitleFacts;

/**
 * The home page: what to continue and what is new (docs/UI-UX.md, Home).
 */
class HomeContent
{
    /** A row holds at most this many. */
    public const ROW = 20;

    /** Rows of one genre on the home page, the genres with most titles first. */
    public const GENRE_ROWS = 6;

    /** Titles in the slider at the top of the page. */
    public const SLIDES = 5;

    /** A genre needs this many titles to get a row. */
    public const GENRE_MIN = 4;

    public function __construct(
        private readonly CatalogBrowser $browser,
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
        private readonly ViewingService $viewing,
        private readonly Cards $cards,
        private readonly TitleFacts $facts,
    ) {
    }

    /**
     * Cards of "Continue watching": partly watched movies and the episode each
     * show goes on with, latest first (ACT-04).
     *
     * @return list<Card>
     */
    public function continueRow(Actor $actor, int $profileId): array
    {
        $entries = $this->viewing->continueLatest($actor, $profileId, self::ROW);
        $tops    = array_map(static fn (array $e): int => $e['title']['show']['id'] ?? $e['title']['id'], $entries);
        $posters = $this->artwork->urls($tops, Artwork::POSTER);
        // The year of a movie card is the one the lists show.
        $found = $this->catalog->contexts($actor, array_map(static fn (array $e): int => $e['title']['id'], $entries));
        $cards = [];

        foreach ($entries as $index => $entry) {
            $title                   = $entry['title'];
            $show                    = $title['show'];
            [$percent, $minutesLeft] = Card::position($entry['position_ms'], $entry['duration_ms']);
            $top                     = $tops[$index];

            $cards[] = new Card(
                $title['id'],
                TitleKind::from($title['kind']),
                $show['name'] ?? $title['name'],
                // The library may have been hidden since the entries were read.
                $show === null ? (($found[$title['id']] ?? null)?->title->releaseYear() ?? $title['year']) : null,
                '/titles/' . $top . ($show === null ? '' : '?season=' . $title['season_number'] . '#episode-' . $title['id']),
                $posters[$top] ?? null,
                $entry['kind'] === 'resume' ? WatchState::Partial : WatchState::Unwatched,
                $percent,
                $minutesLeft,
                durationMs: $entry['duration_ms'],
                playFileId: $entry['media_file_id'],
                episode: $show === null ? null : lang('Browse.code', [$title['season_number'], $title['episode_number']]),
                dismissId: $top,
                positionMs: $entry['position_ms'],
                seasonNumber: $title['season_number'],
                episodeNumber: $title['episode_number'],
            );
        }

        return $cards;
    }

    /**
     * @return list<Card> the newest movies and shows of enabled libraries
     */
    public function recentRow(Actor $actor, int $profileId): array
    {
        $titles = $this->browser->first(
            $actor,
            new BrowseQuery([TitleKind::Movie, TitleKind::Show], enabledOnly: true, sort: BrowseSort::Added),
            self::ROW,
        );

        return $this->cards->of($actor, $profileId, $titles);
    }

    /**
     * Rows by genre: movies and shows of the most common genres, newest first.
     *
     * @return list<array{id: int, name: string, cards: list<Card>}>
     */
    public function genreRows(Actor $actor, int $profileId): array
    {
        $sizes = [];

        foreach ([TitleKind::Movie, TitleKind::Show] as $kind) {
            foreach ($this->facts->genreSizes($this->browser->matchedIds($actor, $kind)) as $id => $genre) {
                $sizes[$id] = ['name' => $genre['name'], 'count' => ($sizes[$id]['count'] ?? 0) + $genre['count']];
            }
        }

        $sizes = array_filter($sizes, static fn (array $genre): bool => $genre['count'] >= self::GENRE_MIN);
        uasort($sizes, static fn (array $a, array $b): int => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        $rows = [];

        foreach (array_slice($sizes, 0, self::GENRE_ROWS, true) as $id => $genre) {
            $titles = $this->browser->first(
                $actor,
                new BrowseQuery([TitleKind::Movie, TitleKind::Show], enabledOnly: true, genreIds: $this->facts->titlesWithGenre($id), sort: BrowseSort::Added),
                self::ROW,
            );

            if ($titles !== []) {
                $rows[] = ['id' => $id, 'name' => $genre['name'], 'cards' => $this->cards->of($actor, $profileId, $titles)];
            }
        }

        return $rows;
    }

    /**
     * The one large title: the last in progress, otherwise the newest addition.
     *
     * @param list<Card> $continue
     * @param list<Card> $recent
     *
     * @return array{card: Card, playFileId: int|null, backdrop: string|null, overview: string|null}|null
     */
    public function featured(Actor $actor, int $profileId, array $continue, array $recent): ?array
    {
        return $this->slides($actor, $profileId, $continue, $recent, 1)[0] ?? null;
    }

    /**
     * The large titles of the home page, in the order of the slider: what is in
     * progress first, then the newest additions; a show appears once.
     *
     * @param list<Card> $continue
     * @param list<Card> $recent
     *
     * @return list<array{card: Card, playFileId: int|null, backdrop: string|null, overview: string|null}>
     */
    public function slides(Actor $actor, int $profileId, array $continue, array $recent, int $limit = self::SLIDES): array
    {
        $picked = [];

        foreach ([[true, $continue], [false, $recent]] as [$inProgress, $cards]) {
            foreach ($cards as $card) {
                $key = $card->dismissId ?? $card->id;

                if (count($picked) < $limit && ! isset($picked[$key])) {
                    $picked[$key] = [$card, $inProgress];
                }
            }
        }

        $contexts  = $this->catalog->contexts($actor, array_map(static fn (array $pick): int => $pick[0]->id, $picked));
        $backdrops = $this->artwork->urls(
            array_values(array_filter(array_map(static fn (array $pick): ?int => ($contexts[$pick[0]->id] ?? null)?->top->id, $picked))),
            Artwork::BACKDROP,
        );
        $slides = [];

        foreach ($picked as [$card, $inProgress]) {
            $top = ($contexts[$card->id] ?? null)?->top;

            if ($top === null) {
                continue;
            }

            $slides[] = [
                'card'       => $card,
                'playFileId' => $inProgress ? $card->playFileId : $this->startingFile($actor, $profileId, $top),
                'backdrop'   => $backdrops[$top->id] ?? null,
                'overview'   => $top->overview,
            ];
        }

        return $slides;
    }

    private function startingFile(Actor $actor, int $profileId, Title $title): ?int
    {
        if ($title->kind === TitleKind::Movie) {
            return $this->viewing->state($actor, $profileId, $title->id)['media_file_id'];
        }

        return $this->viewing->upNext($actor, $profileId, $title->id)['fileId'] ?? null;
    }
}
