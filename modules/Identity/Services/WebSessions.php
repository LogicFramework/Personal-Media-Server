<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;

/**
 * The register of browser sessions (contract §7). The cookie's session data holds a random
 * token whose keyed hash is the row here, so the server alone decides when a browser sign-in
 * ends: six calendar months after it began, or sooner on logout, revocation, suspension and
 * access expiry. The register also feeds the "your sessions" lists.
 */
final class WebSessions
{
    public const MONTHS = 6;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** Six calendar months from now, for a session starting at $from. */
    public static function expiryFor(int $from): int
    {
        return Time::createFromTimestamp($from, 'UTC')->addMonths(self::MONTHS)->getTimestamp();
    }

    /**
     * @return array{token: string, expires_at: int}
     */
    public function start(int $userId, string $address, string $name = 'Browser'): array
    {
        $now   = Time::now()->getTimestamp();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $exp   = self::expiryFor($now);

        $this->db->table('web_sessions')->insert([
            'user_id'      => $userId,
            'token_hash'   => self::hash($token),
            'name'         => mb_substr($name, 0, 60),
            'ip'           => $address,
            'created_at'   => $now,
            'last_used_at' => $now,
            'expires_at'   => $exp,
        ]);

        return ['token' => $token, 'expires_at' => $exp];
    }

    /**
     * Deletes the account's sessions beyond the `$keep` used last, ended ones first. For an account
     * that anonymous visitors sign in to (the public demo).
     */
    public function keepNewest(int $userId, int $keep): void
    {
        $this->db->query(
            'DELETE FROM web_sessions WHERE user_id = ? AND id NOT IN (
                SELECT id FROM web_sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ?
                ORDER BY last_used_at DESC, id DESC LIMIT ?
            )',
            [$userId, $userId, Time::now()->getTimestamp(), max(0, $keep)],
        );
    }

    /**
     * Whether the token is a live session of this account, and counts the use.
     */
    public function touch(string $token, int $userId): bool
    {
        $now = Time::now()->getTimestamp();
        $row = $this->db->table('web_sessions')->where('token_hash', self::hash($token))->get()->getRowArray();

        if ($row === null || (int) $row['user_id'] !== $userId || $row['revoked_at'] !== null || (int) $row['expires_at'] <= $now) {
            return false;
        }

        // At most once a minute: a page with many requests does not write for each.
        if ($now - (int) $row['last_used_at'] >= 60) {
            $this->db->table('web_sessions')->where('id', $row['id'])->update(['last_used_at' => $now]);
        }

        return true;
    }

    public function expiresAt(string $token): ?int
    {
        $row = $this->db->table('web_sessions')->select('expires_at')->where('token_hash', self::hash($token))->get()->getRowArray();

        return $row === null ? null : (int) $row['expires_at'];
    }

    public function end(string $token): void
    {
        $this->db->table('web_sessions')->where('token_hash', self::hash($token))->where('revoked_at', null)
            ->update(['revoked_at' => Time::now()->getTimestamp()]);
    }

    /** @return int the row id of a token's session, or 0 */
    public function idOf(string $token): int
    {
        return (int) ($this->db->table('web_sessions')->select('id')->where('token_hash', self::hash($token))->get()->getRowArray()['id'] ?? 0);
    }

    /** @return list<array<string, mixed>> live sessions of an account */
    public function forAccount(int $userId): array
    {
        return $this->db->query(
            'SELECT * FROM web_sessions WHERE user_id = ? AND revoked_at IS NULL AND expires_at > ? ORDER BY id',
            [$userId, Time::now()->getTimestamp()],
        )->getResultArray();
    }

    public function revoke(int $userId, int $id): bool
    {
        $this->db->table('web_sessions')->where('id', $id)->where('user_id', $userId)->where('revoked_at', null)
            ->update(['revoked_at' => Time::now()->getTimestamp()]);

        return $this->db->affectedRows() > 0;
    }

    /** Revokes every live session of the account except one row (0 spares none). */
    public function revokeOthers(int $userId, int $exceptId): int
    {
        $b = $this->db->table('web_sessions')->where('user_id', $userId)->where('revoked_at', null);

        if ($exceptId > 0) {
            $b->where('id !=', $exceptId);
        }

        $b->update(['revoked_at' => Time::now()->getTimestamp()]);

        return $this->db->affectedRows();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
