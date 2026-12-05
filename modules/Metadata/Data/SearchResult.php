<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

final readonly class SearchResult
{
    public function __construct(
        public TitleKind $kind,
        public int $id,
        public string $name,
        public ?string $originalName,
        public ?string $releaseDate,
        public ?int $year,
        public ?string $overview,
        public float $popularity,
        public ?string $posterPath,
        public DateTimeImmutable $fetchedAt,
    ) {
    }
}
