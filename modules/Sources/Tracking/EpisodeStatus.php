<?php

declare(strict_types=1);

namespace Modules\Sources\Tracking;

use DateTimeImmutable;

/**
 * Derives episode status and the follow view from facts; nothing here reads or writes
 * a database, so the rules can be tested on their own.
 *
 *   available        a file of the episode is in the library
 *   upcoming         it airs or is published in the future
 *   newly published  a source reported it recently and it is not in the library
 *   missing          it aired or was published and is not in the library
 */
final class EpisodeStatus
{
    /** How long a published episode counts as new. */
    public const NEWLY_DAYS = 14;

    public static function of(bool $inLibrary, ?DateTimeImmutable $airDate, ?DateTimeImmutable $publishedAt, DateTimeImmutable $now): string
    {
        if ($inLibrary) {
            return EpisodeLine::AVAILABLE;
        }

        $date = $publishedAt ?? $airDate;

        if ($date === null || $date > $now) {
            return EpisodeLine::UPCOMING;
        }

        if ($publishedAt !== null && $publishedAt >= $now->modify('-' . self::NEWLY_DAYS . ' days')) {
            return EpisodeLine::NEWLY_PUBLISHED;
        }

        return EpisodeLine::MISSING;
    }

    /**
     * @param list<EpisodeLine>      $lines            every expected episode, in viewing order
     * @param array<int, \DateTimeImmutable> $watchedAt title id => when the profile last watched it to the end
     */
    public static function view(int $seriesId, string $name, array $lines, array $watchedAt, bool $includeSpecials): FollowView
    {
        $lines = array_values(array_filter($lines, static fn (EpisodeLine $l): bool => $includeSpecials || $l->season > 0));
        usort($lines, static fn (EpisodeLine $a, EpisodeLine $b): int => [$a->season, $a->episode] <=> [$b->season, $b->episode]);

        $next = null;

        foreach ($lines as $line) {
            if ($line->status === EpisodeLine::AVAILABLE && $line->watch !== EpisodeLine::WATCHED) {
                $next = $line;
                break;
            }
        }

        $last = null;

        foreach ($lines as $line) {
            $at = $line->titleId === null ? null : ($watchedAt[$line->titleId] ?? null);

            if ($line->watch === EpisodeLine::WATCHED && $at !== null && ($last === null || $at > $last)) {
                $last = $at;
            }
        }

        $new = [];

        if ($last !== null) {
            foreach ($lines as $line) {
                if ($line->watch !== EpisodeLine::WATCHED && $line->status !== EpisodeLine::UPCOMING && $line->date !== null && $line->date > $last) {
                    $new[] = $line;
                }
            }
        }

        $lastInLibrary = null;

        foreach ($lines as $i => $line) {
            if ($line->status === EpisodeLine::AVAILABLE) {
                $lastInLibrary = $i;
            }
        }

        $gaps = [];

        foreach ($lines as $i => $line) {
            if ($line->status === EpisodeLine::MISSING && $lastInLibrary !== null && $i < $lastInLibrary) {
                $gaps[] = $line;
            }
        }

        return new FollowView($seriesId, $name, $lines, $next, $new, $gaps);
    }
}
