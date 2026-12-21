<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

/**
 * A scored title and why.
 */
final readonly class Suggestion
{
    /**
     * @param float $score 0 to 1
     * @param array{S: float, P: float, G: float, Q: float, bonus: float} $parts each part before its weight
     * @param array{signals: list<string>, people: list<int>, genres: list<int>, collection: int|null} $reasons
     *        signals as "movie:603", people and genres as TMDB ids
     */
    public function __construct(
        public string $kind,
        public int $tmdbId,
        public float $score,
        public array $parts,
        public ReasonKind $first,
        public array $reasons,
    ) {
    }
}
