<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

final readonly class MovieDetails
{
    /**
     * @param list<Genre>  $genres
     * @param list<Credit> $credits
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $originalName,
        public ?string $releaseDate,
        public ?int $year,
        public ?int $runtimeMs,
        public ?string $overview,
        public ?float $rating,
        public ?string $contentRating,
        public ?string $posterPath,
        public ?string $backdropPath,
        public array $genres,
        public array $credits,
        public DateTimeImmutable $fetchedAt,
        public ?CollectionSummary $collection = null,
        public TitleExtras $extras = new TitleExtras(),
        public ?string $ratingCountry = null,
    ) {
    }
}
