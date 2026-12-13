<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\DeviceService;
use Modules\Identity\Services\SignInService;
use Modules\Identity\Services\WebSessions;

/**
 * The account's sessions on this server: browsers and devices together (contract §7). Ids are
 * `w<id>` for a browser session and `d<id>` for a device, so one list can be revoked by one route.
 */
final class SessionRegistry
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly WebSessions $web,
        private readonly DeviceService $devices,
        private readonly SignInService $signIn,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $userId, ?int $currentWebId, ?int $currentDeviceId): array
    {
        $utc = static fn (int $t): string => gmdate('Y-m-d\TH:i:s\Z', $t);
        $out = [];

        foreach ($this->web->forAccount($userId) as $w) {
            $out[] = [
                'id'           => 'w' . $w['id'],
                'kind'         => 'browser',
                'name'         => (string) $w['name'],
                'platform'     => 'web',
                'created_at'   => $utc((int) $w['created_at']),
                'last_used_at' => $utc((int) $w['last_used_at']),
                'expires_at'   => $utc((int) $w['expires_at']),
                'current'      => $currentWebId !== null && (int) $w['id'] === $currentWebId,
            ];
        }

        foreach ($this->devices->forAccount($userId) as $d) {
            $out[] = [
                'id'           => 'd' . $d->id,
                'kind'         => $d->isView() ? 'tv' : 'app',
                'name'         => $d->name,
                'platform'     => $d->platform,
                'created_at'   => $utc($d->createdAt),
                'last_used_at' => $d->lastUsedAt === null ? null : $utc(strtotime($d->lastUsedAt . ' UTC')),
                'expires_at'   => null,
                'current'      => $currentDeviceId !== null && $d->id === $currentDeviceId,
            ];
        }

        return $out;
    }

    public function revoke(int $userId, string $id, ?string $address): bool
    {
        if (preg_match('/\A([wd])(\d{1,9})\z/', $id, $m) !== 1) {
            return false;
        }

        return $m[1] === 'w'
            ? $this->web->revoke($userId, (int) $m[2])
            : $this->devices->revoke($userId, (int) $m[2], $address);
    }

    /** @return int how many sessions were ended; the current one stays */
    public function revokeOthers(int $userId, ?int $currentWebId, ?int $currentDeviceId, ?string $address): int
    {
        $n = $this->web->revokeOthers($userId, $currentWebId ?? 0);

        foreach ($this->devices->forAccount($userId) as $d) {
            if ($d->id !== $currentDeviceId && $this->devices->revoke($userId, $d->id, $address)) {
                $n++;
            }
        }

        return $n;
    }
}
