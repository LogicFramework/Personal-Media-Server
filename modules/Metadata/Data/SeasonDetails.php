<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

final readonly class SeasonDetails
{
    /**
     * @param list<EpisodeDetails> $episodes
     */
    public function __construct(
        public int $id,
        public int $showId,
        public int $seasonNumber,
        public string $name,
        public ?string $airDate,
        public ?string $overview,
        public ?string $posterPath,
        public array $episodes,
        public DateTimeImmutable $fetchedAt,
    ) {
    }
}
