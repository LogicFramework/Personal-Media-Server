<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

/**
 * The "belongs_to_collection" of a movie.
 */
final readonly class CollectionSummary
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $posterPath,
        public ?string $backdropPath,
    ) {
    }
}
