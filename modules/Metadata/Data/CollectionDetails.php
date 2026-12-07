<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

/**
 * A movie collection as TMDB describes it. Its parts are not kept: the
 * catalog lists the movies it has.
 */
final readonly class CollectionDetails
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $overview,
        public ?string $posterPath,
        public ?string $backdropPath,
        public DateTimeImmutable $fetchedAt,
    ) {
    }
}
