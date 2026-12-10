<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

/**
 * An app or television signed in with its own access token.
 */
final readonly class Device
{
    /**
     * @param array<string, mixed> $state what a browser keeps in its session
     */
    public function __construct(
        public int $id,
        public int $userId,
        public int $identityId,
        public string $name,
        public string $platform,
        public string $scope,
        public array $state,
        public int $createdAt,
        public ?string $lastUsedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row a devices row with the token's last_used_at
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['user_id'],
            (int) $row['identity_id'],
            $row['name'],
            $row['platform'],
            $row['scope'],
            json_decode($row['state'], true, 512, JSON_THROW_ON_ERROR),
            (int) $row['created_at'],
            $row['last_used_at'],
        );
    }

    /** A view device may watch, not manage. */
    public function isView(): bool
    {
        return $this->scope === DeviceService::SCOPE_VIEW;
    }
}
