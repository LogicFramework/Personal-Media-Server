<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A row of the collections table: movies a metadata source says belong together.
 */
final readonly class Collection
{
    public function __construct(
        public int $id,
        public int $tmdbId,
        public string $name,
        public ?string $overview = null,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (int) $row['tmdb_id'], (string) $row['name'], $row['overview'] ?? null);
    }
}
