<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use DateTimeImmutable;

/**
 * Setting and clearing watched state by hand (ACT-06). Pass the movie or episode
 * id, or ShowEpisodes::titleIds() to cascade over a season or show.
 */
final class ManualMarking
{
    /**
     * Titles already watched are left alone. A manual mark is not a play, but it is
     * activity: the show then continues after the marked episodes.
     *
     * @param list<int>            $titleIds
     * @param array<int, Progress> $progress by title id
     *
     * @return array<int, Progress> only the entries to store, by title id
     */
    public function markWatched(array $titleIds, array $progress, DateTimeImmutable $at): array
    {
        $changes = [];

        foreach ($titleIds as $titleId) {
            $current = $progress[$titleId] ?? null;

            if ($current?->state === WatchState::Watched) {
                continue;
            }

            $changes[$titleId] = new Progress(
                WatchState::Watched,
                0,
                $current?->durationMs,
                $current?->playCount ?? 0,
                $at,
            );
        }

        return $changes;
    }

    /**
     * Clearing forgets position and play count; watch history is not affected.
     *
     * @param list<int>            $titleIds
     * @param array<int, Progress> $progress by title id
     *
     * @return list<int> title ids whose progress must be removed
     */
    public function clearWatched(array $titleIds, array $progress): array
    {
        return array_values(array_filter(
            $titleIds,
            static fn (int $titleId): bool => isset($progress[$titleId]),
        ));
    }
}
