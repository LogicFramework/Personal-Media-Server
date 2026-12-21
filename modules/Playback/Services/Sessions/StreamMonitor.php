<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Sessions;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Identity\Services\AuditLog;
use Modules\Playback\Services\Grants\GrantService;

/**
 * Playback sessions of everyone, for administrators (ADM-04). Callers check
 * that the one asking is an administrator. Tokens are never read.
 */
final class StreamMonitor
{
    public const LIMIT = 200;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly GrantService $grants,
        private readonly AuditLog $audit,
        private readonly PlaybackLimits $limits,
    ) {
    }

    /**
     * Sessions whose grant can still be used, the one heard from last first.
     *
     * @return list<array{id: string, username: string|null, profile: string|null, file: string, target: string, mode: string, status: string|null, startedAt: int, seenAt: int, inUse: bool}>
     *         username and profile are null for command-line trial grants; status is null for Direct Play
     */
    public function active(): array
    {
        $now      = Time::now('UTC')->getTimestamp();
        $sessions = $this->db->prefixTable('playback_sessions');
        $users    = $this->db->prefixTable(config('Auth')->tables['users']);
        $profiles = $this->db->prefixTable('profiles');
        $e        = Dialect::of($this->db);

        $rows = $this->db->query(
            "SELECT s.id, u.username, p.name AS profile, s.media_root_key, s.relative_path, s.target, s.mode, s.status,
                    {$e->epoch('s.created_at')} AS started_at,
                    {$e->epoch('s.last_seen_at')} AS seen_at
             FROM {$sessions} AS s
             LEFT JOIN {$users} AS u ON u.id = s.user_id
             LEFT JOIN {$profiles} AS p ON p.id = s.profile_id
             WHERE s.revoked_at IS NULL AND s.status <> 'stopped' AND s.expires_at > ? AND s.last_seen_at > ?
             ORDER BY s.last_seen_at DESC, s.id
             LIMIT ?",
            [
                gmdate('Y-m-d H:i:sP', $now),
                gmdate('Y-m-d H:i:sP', $now - $this->limits->grantIdleSeconds),
                self::LIMIT,
            ],
        )->getResultArray();

        return array_map(fn (array $row): array => [
            'id'        => $row['id'],
            'username'  => $row['username'],
            'profile'   => $row['profile'],
            'file'      => $row['media_root_key'] . ':' . $row['relative_path'],
            'target'    => $row['target'],
            'mode'      => $row['mode'],
            'status'    => $row['mode'] === 'direct' ? null : $row['status'],
            'startedAt' => (int) $row['started_at'],
            'seenAt'    => (int) $row['seen_at'],
            'inUse'     => $now - (int) $row['seen_at'] <= $this->limits->streamIdleSeconds,
        ], $rows);
    }

    /**
     * Revokes a session; the stream supervisor then stops its FFmpeg.
     *
     * @return bool false when there is no such session left to stop
     */
    public function stop(int $actorId, string $id, ?string $address = null): bool
    {
        if (! $this->grants->revoke($id)) {
            return false;
        }

        $this->audit->record('playback.revoked', $actorId, address: $address, context: [
            'reason'  => 'administrator',
            'session' => $id,
        ]);

        return true;
    }
}
