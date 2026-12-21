<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

final readonly class ShowDetails
{
    /**
     * @param list<Genre>         $genres
     * @param list<Credit>        $credits
     * @param list<SeasonSummary> $seasons
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $originalName,
        public ?string $firstAirDate,
        public ?int $year,
        public ?string $overview,
        public ?float $rating,
        public ?string $contentRating,
        public ?string $posterPath,
        public ?string $backdropPath,
        public array $genres,
        public array $credits,
        public array $seasons,
        public DateTimeImmutable $fetchedAt,
        public TitleExtras $extras = new TitleExtras(),
        public ?string $ratingCountry = null,
    ) {
    }
}
