<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

final readonly class SeasonSummary
{
    public function __construct(
        public int $id,
        public int $seasonNumber,
        public string $name,
        public ?string $airDate,
        public ?string $overview,
        public ?string $posterPath,
        public int $episodeCount,
    ) {
    }
}
