<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Modules\Identity\Services\AuditLog;

/**
 * The hand-over to the host's update script (deploy/update/pms-update.sh). The container only
 * writes a request file into a shared folder and reads the answer; it never controls Docker.
 */
final class UpdateBridge
{
    /** The script touches `alive` every minute; this long without it means it is not installed. */
    private const ALIVE_WITHIN = 180;

    public function __construct(private readonly AuditLog $audit, private readonly ?string $dir = null)
    {
    }

    private function dir(): ?string
    {
        $dir = $this->dir ?? (string) getenv('PMS_UPDATE_DIR');

        return $dir !== '' && is_dir($dir) ? rtrim($dir, '/\\') : null;
    }

    /** Whether a host script is answering, which is what makes the button useful. */
    public function isReady(): bool
    {
        $dir = $this->dir();

        if ($dir === null || ! is_file($dir . '/alive')) {
            return false;
        }

        return time() - (int) trim((string) @file_get_contents($dir . '/alive')) <= self::ALIVE_WITHIN;
    }

    public function isPending(): bool
    {
        $dir = $this->dir();

        return $dir !== null && is_file($dir . '/request');
    }

    /** @return array{state: string, message: string, at: int, from: string, to: string}|null */
    public function status(): ?array
    {
        $dir  = $this->dir();
        $data = $dir !== null && is_file($dir . '/status.json') ? json_decode((string) @file_get_contents($dir . '/status.json'), true) : null;

        if (! is_array($data) || ! isset($data['state'])) {
            return null;
        }

        return [
            'state'   => (string) $data['state'],
            'message' => mb_substr((string) ($data['message'] ?? ''), 0, 300),
            'at'      => (int) ($data['at'] ?? 0),
            'from'    => substr((string) ($data['from'] ?? ''), 0, 40),
            'to'      => substr((string) ($data['to'] ?? ''), 0, 40),
        ];
    }

    /** @return bool false when the host script is not answering or a request is already waiting */
    public function request(int $actorId, string $address): bool
    {
        $dir = $this->dir();

        if ($dir === null || ! $this->isReady() || $this->isPending() || ($this->status()['state'] ?? '') === 'running') {
            return false;
        }

        if (@file_put_contents($dir . '/request', (string) time()) === false) {
            return false;
        }

        $this->audit->record('server.update_requested', $actorId, address: $address);

        return true;
    }
}
