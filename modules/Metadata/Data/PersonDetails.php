<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

/** A person as TMDB describes them. */
final readonly class PersonDetails
{
    /**
     * @param array<string, string>  $biographies by language ("en", "ro"); only those that have a text
     * @param list<FilmographyEntry> $filmography every movie and show TMDB credits them in, the newest first
     */
    public function __construct(
        public int $id,
        public string $name,
        public array $biographies,
        public ?string $birthday,
        public ?string $deathday,
        public ?string $placeOfBirth,
        public ?string $profilePath,
        public DateTimeImmutable $fetchedAt,
        public ?string $imdbId = null,
        public array $filmography = [],
    ) {
    }
}
