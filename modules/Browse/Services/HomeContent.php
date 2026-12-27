<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\ActivityException;
use Modules\Activity\Services\ContinueList;
use Modules\Activity\Services\NextUp;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Activity\Services\StateOverview;
use Modules\Activity\Services\TitleState;
use Modules\Activity\Services\ViewingService;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\ExpectedEpisodes;
use Modules\Catalog\Services\ShowGaps;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Discovery\Services\SuggestionPages;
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
        private readonly ContinueList $continueList,
        private readonly NextUp $nextUp,
        private readonly Cards $cards,
        private readonly TitleFacts $facts,
        private readonly StateOverview $states,
        private readonly ?ExpectedEpisodes $expected = null,
        private readonly ?SuggestionPages $suggestions = null,
    ) {
    }

    /**
     * The last row: titles the server does not have, suggested to the profile. Nothing plays;
     * each leads to its place on the Discover page.
     *
     * @return list<Card>
     */
    public function discoverRow(Actor $actor, int $profileId): array
    {
        return array_map(static fn (array $item): Card => new Card(
            $item['tmdbId'],
            $item['kind'] === 'show' ? TitleKind::Show : TitleKind::Movie,
            $item['name'],
            $item['year'],
            '/suggestions#s-' . $item['kind'] . '-' . $item['tmdbId'],
            $item['poster'],
        ), $this->suggestions?->row($actor, $profileId) ?? []);
    }

    /**
     * Cards of "Continue watching": partly watched movies and the episode each
     * show goes on with, latest first (ACT-04).
     *
     * @return list<Card>
     */
    public function continueRow(Actor $actor, int $profileId): array
    {
        $entries = $this->continueList->continueLatest($actor, $profileId, self::ROW);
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
     * Shows with aired episodes that have no file, for administrators only: what to look for
     * (ADM-06). The show whose newest missing episode aired last comes first; the card says how
     * many are missing and which is the oldest. Read-only, like the page /admin/episodes.
     *
     * @return list<Card>
     */
    public function missingRow(Actor $actor, int $profileId): array
    {
        if (! $actor->isAdmin || $this->expected === null) {
            return [];
        }

        $gaps = [];

        foreach ($this->expected->report() as $show) {
            $gaps[$show->showId] = $show;
        }

        $latest = static fn (ShowGaps $s): string => (string) $s->missing[array_key_last($s->missing)]->airDate;
        uasort($gaps, static fn (ShowGaps $a, ShowGaps $b): int => strcmp($latest($b), $latest($a)));
        $gaps = array_slice($gaps, 0, self::ROW, true);

        if ($gaps === []) {
            return [];
        }

        $titles = $this->browser->first($actor, new BrowseQuery([TitleKind::Show], onlyIds: array_keys($gaps)), self::ROW);
        $cards  = [];

        foreach ($this->cards->of($actor, $profileId, $titles) as $card) {
            $cards[$card->id] = $card;
        }

        $row = [];

        foreach ($gaps as $id => $show) {
            if (! isset($cards[$id])) {
                continue;
            }

            $first = $show->missing[0];
            $card  = $cards[$id];
            $row[] = new Card(
                $card->id,
                $card->kind,
                $card->name,
                null,
                $card->url,
                $card->poster,
                episode: lang('Browse.home.missingLine', [count($show->missing), sprintf('S%02dE%02d', $first->season, $first->episode)]),
            );
        }

        return $row;
    }

    /**
     * Movies the profile has not started, newest first.
     *
     * @return list<Card>
     */
    public function unwatchedMovies(Actor $actor, int $profileId): array
    {
        $except = array_keys(array_filter(
            $this->states->played($profileId),
            static fn (TitleState $state): bool => $state->state !== WatchState::Unwatched,
        ));
        $titles = $this->browser->first(
            $actor,
            new BrowseQuery([TitleKind::Movie], enabledOnly: true, exceptIds: $except, sort: BrowseSort::Added),
            self::ROW,
        );

        return $this->cards->of($actor, $profileId, $titles);
    }

    /**
     * The next episode still to watch of the newest shows that have one. A show that is in
     * "Continue watching" is left out: it is there already.
     *
     * @param list<Card> $continue
     *
     * @return list<Card> episode cards, one per show
     */
    public function unwatchedEpisodes(Actor $actor, int $profileId, array $continue): array
    {
        $inContinue = array_flip(array_filter(array_map(static fn (Card $card): ?int => $card->dismissId, $continue)));
        $shows      = $this->browser->first(
            $actor,
            new BrowseQuery([TitleKind::Show], enabledOnly: true, sort: BrowseSort::Added),
            self::ROW * 2,
        );
        $cards = [];

        foreach ($this->cards->of($actor, $profileId, $shows) as $show) {
            if (count($cards) >= self::ROW) {
                break;
            }

            if (($show->remaining ?? 0) < 1 || isset($inContinue[$show->id])) {
                continue;
            }

            try {
                $next = $this->nextUp->upNext($actor, $profileId, $show->id);
            } catch (ActivityException) {
                continue;
            }

            // "resume" is in "Continue watching"; "again" is a show with nothing left.
            if ($next === null || ! in_array($next['kind'], ['start', 'next'], true)) {
                continue;
            }

            $episode = $next['title'];
            $cards[] = new Card(
                $episode->id,
                TitleKind::Episode,
                $show->name,
                null,
                '/titles/' . $show->id . '?season=' . $episode->seasonNumber . '#episode-' . $episode->id,
                $show->poster,
                WatchState::Unwatched,
                playFileId: $next['fileId'],
                episode: lang('Browse.code', [$episode->seasonNumber, $episode->episodeNumber]),
                seasonNumber: $episode->seasonNumber,
                episodeNumber: $episode->episodeNumber,
            );
        }

        return $cards;
    }

    /**
     * Rows by genre: movies and shows of the most common genres, newest first. Genres with
     * exactly the same titles share one row, named after all of them.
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

        foreach ($sizes as $id => $genre) {
            $query = $this->genreQuery($id);

            // Two genres with exactly the same titles are one choice: they share a row. Only
            // genres of the same size can be, so the whole lists are read for those alone.
            foreach ($rows as $at => $row) {
                if ($row['count'] === $genre['count'] && $this->titleIds($actor, $this->genreQuery($row['id']), $genre['count']) === $this->titleIds($actor, $query, $genre['count'])) {
                    $rows[$at]['name'] .= ' · ' . $genre['name'];

                    continue 2;
                }
            }

            if (count($rows) === self::GENRE_ROWS) {
                continue;
            }

            $titles = $this->browser->first($actor, $query, self::ROW);

            if ($titles !== []) {
                $rows[] = ['id' => $id, 'name' => $genre['name'], 'count' => $genre['count'], 'cards' => $this->cards->of($actor, $profileId, $titles)];
            }
        }

        return array_map(static fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'cards' => $row['cards']], $rows);
    }

    private function genreQuery(int $genreId): BrowseQuery
    {
        return new BrowseQuery([TitleKind::Movie, TitleKind::Show], enabledOnly: true, genreIds: $this->facts->titlesWithGenre($genreId), sort: BrowseSort::Added);
    }

    /** @return list<int> in ascending order */
    private function titleIds(Actor $actor, BrowseQuery $query, int $limit): array
    {
        $ids = array_map(static fn ($title): int => $title->id, $this->browser->first($actor, $query, $limit));
        sort($ids);

        return $ids;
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

        return $this->nextUp->upNext($actor, $profileId, $title->id)['fileId'] ?? null;
    }
}
