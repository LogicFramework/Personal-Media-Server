<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What a profile has done with one movie or episode. Null stands for unwatched.
 */
final readonly class Progress
{
    public function __construct(
        public WatchState $state,
        public int $positionMs,
        public ?int $durationMs,
        public int $playCount,
        public DateTimeImmutable $lastPlayedAt,
    ) {
        if ($state === WatchState::Unwatched) {
            throw new InvalidArgumentException('Unwatched titles have no progress.');
        }

        if ($positionMs < 0 || $playCount < 0) {
            throw new InvalidArgumentException('Position and play count cannot be negative.');
        }
    }

    /** Where playback starts: a watched title starts over. */
    public function resumePositionMs(): int
    {
        return $this->state === WatchState::Partial ? $this->positionMs : 0;
    }
}
