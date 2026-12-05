<?php

declare(strict_types=1);

namespace Modules\Library\Services;

use Modules\Library\Recognition\LibraryKind;

/**
 * A row of the libraries table.
 */
final readonly class Library
{
    public function __construct(
        public int $id,
        public string $name,
        public LibraryKind $kind,
        public bool $enabled,
        public ?int $scanIntervalMinutes,
        public ?int $ownerUserId = null,
        public bool $sharedAll = false,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            $row['name'],
            LibraryKind::from($row['kind']),
            in_array($row['enabled'], [true, 't', '1', 1], true),
            $row['scan_interval_minutes'] === null ? null : (int) $row['scan_interval_minutes'],
            $row['owner_user_id'] === null ? null : (int) $row['owner_user_id'],
            in_array($row['shared_all'], [true, 't', '1', 1], true),
        );
    }
}
