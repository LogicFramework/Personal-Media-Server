<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

use DateTimeImmutable;

final readonly class SearchResult
{
    /**
     * @param list<string> $otherNames alternative and translated names, when they were asked for
     */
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
        public array $otherNames = [],
    ) {
    }

    /**
     * The same result, with every other name the record is known by.
     *
     * @param list<string> $names
     */
    public function knownAs(array $names): self
    {
        return new self(
            $this->kind,
            $this->id,
            $this->name,
            $this->originalName,
            $this->releaseDate,
            $this->year,
            $this->overview,
            $this->popularity,
            $this->posterPath,
            $this->fetchedAt,
            $names,
        );
    }
}
