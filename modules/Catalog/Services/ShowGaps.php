<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * What one show lacks: the episodes that have aired and have no file, and the next one to come.
 */
final readonly class ShowGaps
{
    /**
     * @param list<ExpectedEpisode> $missing aired, without a present file; oldest first
     * @param int                   $coming  episodes not aired yet or without a date, whatever the season
     */
    public function __construct(
        public int $showId,
        public string $name,
        public ?int $year,
        public array $missing,
        public ?ExpectedEpisode $next,
        public int $coming,
    ) {
    }
}
