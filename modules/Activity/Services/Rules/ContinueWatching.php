<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use DateTimeImmutable;

/**
 * Partially watched movies plus one entry per show in progress, most recent
 * activity first (ACT-04). Titles without a present file are left out.
 */
final class ContinueWatching
{
    /**
     * @param list<int>            $movieIds playable movies
     * @param list<ShowEpisodes>   $shows
     * @param array<int, Progress> $progress one profile's progress, by title id
     *
     * @return list<ContinueEntry>
     */
    public function build(array $movieIds, array $shows, array $progress): array
    {
        $entries = [];

        foreach ($movieIds as $movieId) {
            $current = $progress[$movieId] ?? null;

            if ($current?->state === WatchState::Partial) {
                $entries[] = new ContinueEntry($movieId, null, ContinueKind::Resume, $current->positionMs, $current->lastPlayedAt);
            }
        }

        foreach ($shows as $show) {
            $entry = $this->forShow($show, $progress);

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        usort($entries, static fn (ContinueEntry $a, ContinueEntry $b): int => [$b->lastActivityAt, $a->titleId]
            <=> [$a->lastActivityAt, $b->titleId]);

        return $entries;
    }

    /**
     * In order of preference:
     *  1. the latest activity is a partial episode: resume it;
     *  2. otherwise the first unwatched or partial episode after the last one watched,
     *     ignoring a special watched in between regular episodes;
     *  3. otherwise the most recent partial episode left behind.
     *
     * @param array<int, Progress> $progress
     */
    private function forShow(ShowEpisodes $show, array $progress): ?ContinueEntry
    {
        $played = array_values(array_filter(
            $show->episodes,
            static fn (Episode $episode): bool => isset($progress[$episode->titleId]),
        ));

        if ($played === []) {
            return null;
        }

        // Newest first. Episodes sharing a timestamp (one file, or one manual mark) stay in viewing order.
        usort($played, static fn (Episode $a, Episode $b): int => $progress[$b->titleId]->lastPlayedAt
            <=> $progress[$a->titleId]->lastPlayedAt);

        $lastActivityAt = $progress[$played[0]->titleId]->lastPlayedAt;
        $latest = array_filter(
            $played,
            static fn (Episode $episode): bool => $progress[$episode->titleId]->lastPlayedAt == $lastActivityAt,
        );

        foreach ($latest as $episode) {
            if ($episode->isPlayable() && $progress[$episode->titleId]->state === WatchState::Partial) {
                return $this->entry($show, $episode, $progress, $lastActivityAt);
            }
        }

        $anchor = $this->anchor($played, $progress);

        if ($anchor !== null) {
            foreach ($show->following($anchor->titleId) as $episode) {
                if ($episode->isPlayable() && ($progress[$episode->titleId] ?? null)?->state !== WatchState::Watched) {
                    return $this->entry($show, $episode, $progress, $lastActivityAt);
                }
            }
        }

        foreach ($played as $episode) {
            if ($episode->isPlayable() && $progress[$episode->titleId]->state === WatchState::Partial) {
                return $this->entry($show, $episode, $progress, $lastActivityAt);
            }
        }

        return null;
    }

    /**
     * The most recently watched regular episode, or special if no regular one is
     * watched. Among equal timestamps the furthest in viewing order wins.
     *
     * @param list<Episode>        $played newest first
     * @param array<int, Progress> $progress
     */
    private function anchor(array $played, array $progress): ?Episode
    {
        $anchor = null;

        foreach ($played as $episode) {
            if ($progress[$episode->titleId]->state !== WatchState::Watched) {
                continue;
            }

            if (
                $anchor === null
                || ($anchor->isSpecial() && ! $episode->isSpecial())
                || ($anchor->isSpecial() === $episode->isSpecial()
                    && $progress[$episode->titleId]->lastPlayedAt == $progress[$anchor->titleId]->lastPlayedAt)
            ) {
                $anchor = $episode;
            }
        }

        return $anchor;
    }

    /** @param array<int, Progress> $progress */
    private function entry(ShowEpisodes $show, Episode $episode, array $progress, DateTimeImmutable $lastActivityAt): ContinueEntry
    {
        $position = ($progress[$episode->titleId] ?? null)?->resumePositionMs() ?? 0;

        return new ContinueEntry(
            $episode->titleId,
            $show->showId,
            $position > 0 ? ContinueKind::Resume : ContinueKind::NextUp,
            $position,
            $lastActivityAt,
        );
    }
}
