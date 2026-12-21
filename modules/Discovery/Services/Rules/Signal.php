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
     * @param bool               $explains   false for a title that only fills a cold start: it counts, but is
     *                                       never named as the reason of a suggestion
     */
    public function __construct(
        public string $kind,
        public int $tmdbId,
        public float $weight,
        public array $genreIds,
        public array $credits,
        public array $recommends,
        public bool $explains = true,
    ) {
    }

    public function key(): string
    {
        return $this->kind . ':' . $this->tmdbId;
    }
}
