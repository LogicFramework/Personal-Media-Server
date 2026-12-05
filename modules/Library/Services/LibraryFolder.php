<?php

declare(strict_types=1);

namespace Modules\Library\Services;

final readonly class LibraryFolder
{
    /**
     * @param string $relativePath Below the media root, "" for the root itself.
     */
    public function __construct(
        public int $id,
        public int $libraryId,
        public string $rootKey,
        public string $relativePath,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (int) $row['library_id'], $row['root_key'], $row['relative_path']);
    }

    public function label(): string
    {
        return $this->rootKey . ':' . $this->relativePath;
    }
}
