<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

/**
 * What TMDB says about a movie or show in a row of a list (recommendations, a person's credits):
 * enough to suggest it without asking for its own record. Adult titles never become one.
 */
final readonly class CandidateRecord
{
    /**
     * @param string|null $releaseDate `YYYY-MM-DD`; a show's first air date
     * @param list<int>   $genreIds    TMDB's genre ids
     * @param float|null  $rating      TMDB's average, null without votes
     */
    public function __construct(
        public TitleKind $kind,
        public int $tmdbId,
        public string $name,
        public ?string $releaseDate,
        public ?string $posterPath,
        public ?string $overview,
        public array $genreIds,
        public ?float $rating,
        public ?int $votes,
        public ?string $originalLanguage,
    ) {
    }
}
