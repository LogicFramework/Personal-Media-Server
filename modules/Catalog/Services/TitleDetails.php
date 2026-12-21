<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use DateTimeImmutable;

/**
 * What a metadata source says about one title. Null means "not known"; a field
 * a person locked is kept whatever is given here (REC-07).
 */
final readonly class TitleDetails
{
    /**
     * @param string|null $ratingCountry ISO 3166-1 country of the content rating, which says how
     *                                   its label is read as an age (AgeRatings)
     */
    public function __construct(
        public DateTimeImmutable $fetchedAt,
        public ?string $name = null,
        public ?string $originalName = null,
        public ?string $releaseDate = null,
        public ?int $runtimeMs = null,
        public ?string $overview = null,
        public ?float $rating = null,
        public ?string $contentRating = null,
        public ?int $tmdbId = null,
        public ?string $ratingCountry = null,
    ) {
    }
}
