<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use InvalidArgumentException;

/**
 * Configurable thresholds (REQUIREMENTS §3.3).
 */
final readonly class ProgressRules
{
    public function __construct(
        public int $recordAfterMs = 60_000,
        public int $watchedPercent = 90,
    ) {
        if ($recordAfterMs < 0) {
            throw new InvalidArgumentException('The recording threshold cannot be negative.');
        }

        if ($watchedPercent < 1 || $watchedPercent > 100) {
            throw new InvalidArgumentException('The watched threshold must be between 1 and 100 percent.');
        }
    }

    /** An unknown or non-positive duration can never reach the threshold. */
    public function reachesWatched(int $positionMs, ?int $durationMs): bool
    {
        return $durationMs !== null && $durationMs > 0
            && $positionMs * 100 >= $durationMs * $this->watchedPercent;
    }
}
