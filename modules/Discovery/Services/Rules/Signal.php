<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

/**
 * A title that says something about a profile's taste: watched, liked or disliked, with a
 * weight that already holds how long ago (§8, Signals).
 */
final readonly class Signal
{
    /**
     * @param string             $kind       "movie" or "show"
     * @param float              $weight     positive for what was liked or watched, negative for a dislike
     * @param list<int>          $genreIds   TMDB genre ids
     * @param list<PersonCredit> $credits
     * @param list<int>          $recommends TMDB ids TMDB recommends beside it, the closest first
     */
    public function __construct(
        public string $kind,
        public int $tmdbId,
        public float $weight,
        public array $genreIds,
        public array $credits,
        public array $recommends,
    ) {
    }

    public function key(): string
    {
        return $this->kind . ':' . $this->tmdbId;
    }
}
