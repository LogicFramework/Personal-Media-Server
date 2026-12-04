<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

final readonly class EpisodeDetails
{
    /**
     * @param list<Credit> $credits Guest stars, directors and writers. The regular cast belongs to the show.
     */
    public function __construct(
        public int $id,
        public int $showId,
        public int $seasonNumber,
        public int $episodeNumber,
        public string $name,
        public ?string $airDate,
        public ?int $runtimeMs,
        public ?string $overview,
        public ?float $rating,
        public ?string $stillPath,
        public array $credits,
        public DateTimeImmutable $fetchedAt,
    ) {
    }
}
