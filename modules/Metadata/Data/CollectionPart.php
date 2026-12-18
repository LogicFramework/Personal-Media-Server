<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

/** One movie of a collection, as TMDB lists it. */
final readonly class CollectionPart
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $releaseDate,
    ) {
    }
}
