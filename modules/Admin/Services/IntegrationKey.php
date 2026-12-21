<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use CodeIgniter\I18n\Time;
use Modules\Access\Services\Secrets;
use Modules\Identity\Services\AuditLog;

/**
 * The one key with which Sonarr, Radarr or a script may ask for a scan (ADM-08). It is shown once,
 * when it is made; only a keyed hash of it is stored (as for sign-in codes), so a copy of the
 * database does not give it away. A new key replaces the old one.
 */
final class IntegrationKey
{
    private const HASH    = 'Integrations.scanKeyHash';
    private const CREATED = 'Integrations.scanKeyCreatedAt';
    private const PURPOSE = 'integration_scan_key';

    /** Longer values are not compared at all. */
    private const MAX_LENGTH = 200;

    public function __construct(private readonly AuditLog $audit)
    {
    }

    /** When the current key was made (UTC, `Y-m-d H:i:s`); null without one. */
    public function createdAt(): ?string
    {
        $at = (string) service('settings')->get(self::CREATED);

        return $at === '' || (string) service('settings')->get(self::HASH) === '' ? null : $at;
    }

    /** Makes a new key, which replaces the old one, and returns it for the one time it is shown. */
    public function create(int $actorId, ?string $address = null): string
    {
        $key      = 'pms_' . Secrets::token(32);
        $replaced = $this->createdAt() !== null;

        service('settings')->set(self::HASH, Secrets::hmac(self::PURPOSE, $key));
        service('settings')->set(self::CREATED, Time::now('UTC')->format('Y-m-d H:i:s'));
        $this->audit->record('integrations.key_created', $actorId, address: $address, context: ['replaced' => $replaced]);

        return $key;
    }

    public function revoke(int $actorId, ?string $address = null): void
    {
        if ($this->createdAt() === null) {
            return;
        }

        service('settings')->forget(self::HASH);
        service('settings')->forget(self::CREATED);
        $this->audit->record('integrations.key_revoked', $actorId, address: $address);
    }

    /** Compared in constant time; false while no key exists. */
    public function matches(string $presented): bool
    {
        $hash = (string) service('settings')->get(self::HASH);

        if ($hash === '' || $presented === '' || strlen($presented) > self::MAX_LENGTH) {
            return false;
        }

        return Secrets::equals($hash, Secrets::hmac(self::PURPOSE, $presented));
    }
}
