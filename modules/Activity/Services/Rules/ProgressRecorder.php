<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Applies one position report to a title (ACT-01, ACT-03).
 *
 * For a file that holds several episodes, apply the same report to each of them.
 */
final readonly class ProgressRecorder
{
    public function __construct(private ProgressRules $rules = new ProgressRules())
    {
    }

    /**
     * @param int|null $durationMs null or non-positive when unknown
     * @param bool     $ended      the player reached the end; only trusted when the duration is unknown
     * @param bool     $completes  false for a part of a title that goes on in another file:
     *                             it can never make the title watched
     *
     * @return Progress|null the new progress; `$current` itself (possibly null) when the report is ignored
     */
    public function record(
        ?Progress $current,
        int $positionMs,
        ?int $durationMs,
        DateTimeImmutable $at,
        bool $ended = false,
        bool $completes = true,
    ): ?Progress {
        if ($positionMs < 0) {
            throw new InvalidArgumentException('Position cannot be negative.');
        }

        if ($durationMs !== null && $durationMs <= 0) {
            $durationMs = null;
        }

        if ($durationMs !== null) {
            $positionMs = min($positionMs, $durationMs);
        }

        // Reaching the end counts even for titles shorter than the recording threshold.
        $watched = $completes
            && ($this->rules->reachesWatched($positionMs, $durationMs) || ($ended && $durationMs === null));

        if (! $watched && $positionMs < $this->rules->recordAfterMs) {
            return $current;
        }

        // Reports keep arriving after the threshold; only entering "watched" counts as a play.
        $newPlay = $watched && $current?->state !== WatchState::Watched;

        return new Progress(
            $watched ? WatchState::Watched : WatchState::Partial,
            $positionMs,
            $durationMs,
            ($current?->playCount ?? 0) + ($newPlay ? 1 : 0),
            $at,
        );
    }
}
