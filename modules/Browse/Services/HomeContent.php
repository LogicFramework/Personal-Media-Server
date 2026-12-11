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

/**
 * The home page: what to continue and what is new (docs/UI-UX.md, Home).
 */
class HomeContent
{
    /** A row holds at most this many. */
    public const ROW = 20;

    public function __construct(
        private readonly CatalogBrowser $browser,
        private readonly Catalog $catalog,
        private readonly Artwork $artwork,
        private readonly ViewingService $viewing,
        private readonly Cards $cards,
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
     * The one large title: the last in progress, otherwise the newest addition.
     *
     * @param list<Card> $continue
     * @param list<Card> $recent
     *
     * @return array{card: Card, playFileId: int|null, backdrop: string|null, overview: string|null}|null
     */
    public function featured(Actor $actor, int $profileId, array $continue, array $recent): ?array
    {
        $card    = $continue[0] ?? $recent[0] ?? null;
        $context = $card === null ? null : ($this->catalog->contexts($actor, [$card->id])[$card->id] ?? null);

        if ($card === null || $context === null) {
            return null;
        }

        $top = $context->top;

        return [
            'card'       => $card,
            'playFileId' => $continue === [] ? $this->startingFile($actor, $profileId, $top) : $card->playFileId,
            'backdrop'   => $this->artwork->urls([$top->id], Artwork::BACKDROP)[$top->id] ?? null,
            'overview'   => $top->overview,
        ];
    }

    private function startingFile(Actor $actor, int $profileId, Title $title): ?int
    {
        if ($title->kind === TitleKind::Movie) {
            return $this->viewing->state($actor, $profileId, $title->id)['media_file_id'];
        }

        return $this->viewing->upNext($actor, $profileId, $title->id)['fileId'] ?? null;
    }
}
