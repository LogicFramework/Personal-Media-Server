<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

/**
 * What TMDB also says about a movie or show in the answer that describes it: nothing here
 * costs a request of its own.
 */
final readonly class TitleExtras
{
    /**
     * @param string|null                                                                         $status          as TMDB names it, lower case with underscores ("returning_series", "ended", "released")
     * @param string|null                                                                         $network         where a show is broadcast first
     * @param string|null                                                                         $nextAirDate     `YYYY-MM-DD` of the next episode TMDB knows of
     * @param string|null                                                                         $trailerKey      the YouTube id of the trailer
     * @param list<int>                                                                           $recommendations TMDB ids of titles of the same kind, the closest first
     * @param array<string, array{name: string|null, overview: string|null, tagline: string|null}> $translations    by language ("ro")
     * @param list<CandidateRecord>                                                               $candidates      the recommended titles as the rows describe them, adult ones left out
     * @param int|null                                                                            $votes           how many votes TMDB's rating of the title rests on
     */
    public function __construct(
        public ?string $tagline = null,
        public ?string $status = null,
        public ?string $originalLanguage = null,
        public ?string $originCountry = null,
        public ?string $imdbId = null,
        public ?string $network = null,
        public ?string $nextAirDate = null,
        public ?string $trailerKey = null,
        public ?string $logoPath = null,
        public array $recommendations = [],
        public array $translations = [],
        public array $candidates = [],
        public ?int $votes = null,
    ) {
    }
}
