<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

/**
 * A movie collection as TMDB describes it, with the movies it is made of.
 */
final readonly class CollectionDetails
{
    /**
     * @param list<CollectionPart> $parts
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $overview,
        public ?string $posterPath,
        public ?string $backdropPath,
        public DateTimeImmutable $fetchedAt,
        public array $parts = [],
    ) {
    }
}
