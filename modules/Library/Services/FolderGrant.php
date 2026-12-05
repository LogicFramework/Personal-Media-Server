<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * A folder an administrator lets an account build libraries from.
 */
final readonly class FolderGrant
{
    /**
     * @param string $relativePath Below the media root with links resolved, "" for the root itself.
     */
    public function __construct(
        public int $id,
        public int $userId,
        public string $rootKey,
        public string $relativePath,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (int) $row['user_id'], $row['root_key'], $row['relative_path']);
    }

    /**
     * Whether a stored (resolved) folder is this one or lies below it. Compares
     * names only, so that an unmounted disk does not look like a lost permission.
     */
    public function covers(string $rootKey, string $relativePath): bool
    {
        return $rootKey === $this->rootKey
            && ($this->relativePath === '' || $relativePath === $this->relativePath
                || str_starts_with($relativePath, $this->relativePath . '/'));
    }

    public function label(): string
    {
        return $this->rootKey . ':' . $this->relativePath;
    }
}
