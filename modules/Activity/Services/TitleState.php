<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

use DateTimeImmutable;
use Modules\Activity\Services\Rules\WatchState;

/**
 * Where a profile stands with a movie or show (ACT-03).
 */
final readonly class TitleState
{
    /**
     * @param int      $episodes   of a show that count; 0 for a movie
     * @param int      $watched    episodes of them
     * @param int      $positionMs where a partly watched movie resumes; 0 otherwise
     * @param int|null $durationMs of a movie with progress
     */
    public function __construct(
        public WatchState $state,
        public int $episodes = 0,
        public int $watched = 0,
        public int $positionMs = 0,
        public ?int $durationMs = null,
        public ?DateTimeImmutable $lastPlayedAt = null,
    ) {
    }
}
