<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use App\Support\Demo;
use CodeIgniter\Database\BaseConnection;

/**
 * Security-relevant events (docs/DATABASE.md, audit_events).
 * Never pass passwords, PINs or tokens in the context.
 */
class AuditLog
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param array<string, scalar|null> $context
     */
    public function record(
        string $event,
        ?int $userId = null,
        ?int $profileId = null,
        ?string $address = null,
        array $context = [],
    ): void {
        // Visitors of the public demo start and stop videos all day: a row for each would only fill the disk.
        if ($event === 'playback.revoked' && Demo::on()) {
            return;
        }

        $this->db->table('audit_events')->insert([
            'event'      => $event,
            'user_id'    => $userId,
            'profile_id' => $profileId,
            'ip'         => $address,
            'context'    => json_encode((object) $context, JSON_THROW_ON_ERROR),
        ]);
    }
}
