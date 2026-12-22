<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

/**
 * What an NFO file says, as read; whether it is used is decided elsewhere.
 */
final readonly class NfoInfo
{
    /**
     * @param string|null      $imdbId   "tt0133093"
     * @param list<NfoEpisode> $episodes Episode NFOs only.
     * @param string|null      $rating   the content rating as written: "PG-13", "Rated R", "US:PG-13 / DE:FSK 12"
     */
    public function __construct(
        public NfoKind $kind,
        public ?int $tmdbId = null,
        public ?string $imdbId = null,
        public ?int $tvdbId = null,
        public ?string $title = null,
        public ?string $originalTitle = null,
        public ?int $year = null,
        public ?string $plot = null,
        public array $episodes = [],
        public ?string $rating = null,
    ) {
    }

    public function hasIds(): bool
    {
        return $this->tmdbId !== null || $this->imdbId !== null || $this->tvdbId !== null;
    }
}
