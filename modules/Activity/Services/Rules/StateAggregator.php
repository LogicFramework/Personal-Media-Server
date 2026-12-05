<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

/**
 * Derives season and show state from episode progress (ACT-03).
 */
final class StateAggregator
{
    /** @param array<int, Progress> $progress by title id */
    public function season(ShowEpisodes $show, int $seasonNumber, array $progress): AggregateState
    {
        return $this->aggregate($show->season($seasonNumber), $progress);
    }

    /**
     * Specials do not count towards a show, unless it consists of nothing else.
     *
     * @param array<int, Progress> $progress by title id
     */
    public function show(ShowEpisodes $show, array $progress): AggregateState
    {
        $regular = array_values(array_filter(
            $show->episodes,
            static fn (Episode $episode): bool => ! $episode->isSpecial(),
        ));

        return $this->aggregate($regular === [] ? $show->episodes : $regular, $progress);
    }

    /**
     * @param list<Episode>        $episodes
     * @param array<int, Progress> $progress
     */
    private function aggregate(array $episodes, array $progress): AggregateState
    {
        $watched = 0;
        $partial = 0;

        foreach ($episodes as $episode) {
            match (($progress[$episode->titleId] ?? null)?->state) {
                WatchState::Watched => $watched++,
                WatchState::Partial => $partial++,
                default             => null,
            };
        }

        $total = count($episodes);
        $state = match (true) {
            $total > 0 && $watched === $total => WatchState::Watched,
            $watched + $partial > 0           => WatchState::Partial,
            default                           => WatchState::Unwatched,
        };

        return new AggregateState($state, $total, $watched, $partial);
    }
}
