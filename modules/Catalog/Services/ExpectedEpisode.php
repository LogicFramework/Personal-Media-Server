<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * An episode TMDB lists for a show, whether or not there is a file for it.
 */
final readonly class ExpectedEpisode
{
    /**
     * @param string|null $airDate `YYYY-MM-DD`; null while TMDB does not know the day
     */
    public function __construct(
        public int $season,
        public int $episode,
        public string $name,
        public ?string $airDate,
    ) {
    }
}
