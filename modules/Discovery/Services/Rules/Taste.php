<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

/**
 * What a profile's signals say about people and genres (§8, Taste).
 */
final readonly class Taste
{
    /**
     * @param array<int, float> $people   affinity A(p) by TMDB person id
     * @param array<int, float> $genres   affinity G(g) by TMDB genre id
     * @param array<int, float> $genreIdf how much a genre says, ln(1 + N / n_g), by TMDB genre id
     * @param list<int>         $top      the people with the highest positive affinity, highest first
     */
    public function __construct(
        public array $people,
        public array $genres,
        public array $genreIdf,
        private array $top,
    ) {
    }

    /** @return list<int> */
    public function topPeople(): array
    {
        return $this->top;
    }

    public function idf(int $genre): float
    {
        return $this->genreIdf[$genre] ?? 1.0;
    }
}
