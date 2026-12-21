<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use Modules\Activity\Repositories\ProgressRepository;
use Modules\Activity\Services\Rules\Episode;
use Modules\Activity\Services\Rules\Progress;
use Modules\Activity\Services\Rules\ShowEpisodes;
use Modules\Activity\Services\Rules\StateAggregator;
use Modules\Activity\Services\Rules\WatchState;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\TitleKind;

/**
 * The state of many movies and shows at once, for lists: filtering, sorting by
 * "last watched" and badges. It decides nothing about visibility; the lists it
 * restricts are limited to visible libraries by the catalog.
 */
class StateOverview
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly ProgressRepository $progress,
        private readonly StateAggregator $aggregator,
    ) {
    }

    /**
     * Every movie and show the profile has any progress on. Whatever is absent
     * is unwatched and was never played.
     *
     * @return array<int, TitleState> by title id
     */
    public function played(int $profileId): array
    {
        $progress = $this->progress->all($profileId);
        $movies   = $shows = [];

        foreach ($this->catalog->placesOf(array_keys($progress)) as $id => $place) {
            if ($place['kind'] === TitleKind::Movie) {
                $movies[$id] = $this->movie($progress[$id]);
            } elseif ($place['kind'] === TitleKind::Episode) {
                $shows[$place['top']] = true;
            }
        }

        return $movies + $this->shows(array_keys($shows), $progress);
    }

    /** Whether the profile played anything after this moment. */
    public function playedSince(int $profileId, \DateTimeInterface $since): bool
    {
        return $this->progress->playedSince($profileId, $since);
    }

    /** @return list<int> profiles that played anything at or after this moment */
    public function activeProfiles(\DateTimeInterface $since): array
    {
        return $this->progress->activeSince($since);
    }

    /**
     * How many times the profile watched each movie or episode it has progress on.
     *
     * @return array<int, int> by title id
     */
    public function playCounts(int $profileId): array
    {
        return array_map(static fn ($progress): int => $progress->playCount, $this->progress->all($profileId));
    }

    /**
     * The state of these movies and shows, unwatched ones included.
     *
     * @param list<int> $movieIds
     * @param list<int> $showIds
     *
     * @return array<int, TitleState> by title id
     */
    public function of(int $profileId, array $movieIds, array $showIds): array
    {
        $stored = $this->progress->of($profileId, $movieIds);
        $states = [];

        foreach ($movieIds as $id) {
            $states[$id] = isset($stored[$id]) ? $this->movie($stored[$id]) : new TitleState(WatchState::Unwatched);
        }

        return $showIds === [] ? $states : $states + $this->shows($showIds, $this->progress->all($profileId));
    }

    private function movie(Progress $progress): TitleState
    {
        return new TitleState(
            $progress->state,
            positionMs: $progress->resumePositionMs(),
            durationMs: $progress->durationMs,
            lastPlayedAt: $progress->lastPlayedAt,
        );
    }

    /**
     * @param list<int>            $showIds
     * @param array<int, Progress> $progress the profile's, by title id
     *
     * @return array<int, TitleState> by show id
     */
    private function shows(array $showIds, array $progress): array
    {
        $episodes = $played = array_fill_keys($showIds, []);

        foreach ($this->catalog->episodeOutline($showIds) as $row) {
            $own = $progress[$row['id']] ?? null;

            // As TitleSets counts: a file is linked, or the profile has progress.
            if (! $row['filed'] && $own === null) {
                continue;
            }

            $episodes[$row['show']][] = new Episode($row['id'], $row['season'], $row['episode']);

            if ($own !== null) {
                $played[$row['show']][] = $own->lastPlayedAt;
            }
        }

        $states = [];

        foreach ($showIds as $id) {
            $all         = $this->aggregator->show(new ShowEpisodes($id, $episodes[$id]), $progress);
            $states[$id] = new TitleState(
                $all->state,
                $all->total,
                $all->watched,
                lastPlayedAt: $played[$id] === [] ? null : max($played[$id]),
            );
        }

        return $states;
    }
}
