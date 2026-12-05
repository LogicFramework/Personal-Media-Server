<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * What a scan needs to know about a media_files row.
 */
final readonly class MediaFileRecord
{
    public function __construct(
        public int $id,
        public int $folderId,
        public string $relativePath,
        public int $size,
        public int $modifiedAt,
        public ?string $fingerprint,
        public string $status,
        public bool $isProbed,
        public bool $isParsed,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['library_folder_id'],
            $row['relative_path'],
            (int) $row['size_bytes'],
            (int) $row['modified_epoch'],
            $row['fingerprint'],
            $row['status'],
            $row['probed_at'] !== null,
            (int) $row['is_parsed'] === 1,
        );
    }

    public function isMissing(): bool
    {
        return $this->status === 'missing';
    }
}
