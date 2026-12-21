<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use Modules\Identity\Services\AuditLog;

/**
 * Invitations by the administrator: a named email invitation (single recipient) or a shareable
 * link (anyone who then verifies an email address). An invitation never signs anyone in and a
 * visit, a mail scanner or a code request never consumes a use: only a successful verification does.
 */
final class Invitations
{
    public const EXPIRIES = ['24h' => 86_400, '7d' => 604_800, '30d' => 2_592_000, 'never' => null];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly Grants $grants,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * @param array<string, mixed> $in kind, email, label, scopes, expiry (24h, 7d, 30d, never), max_uses
     *        (int or null for unlimited), grant_expires_at (unix or null), limits
     *
     * @return array{id: int, token: string, url: string}
     *
     * @throws AccessException
     */
    public function create(int $actorId, array $in, ?string $address = null): array
    {
        $kind  = (string) ($in['kind'] ?? '');
        $email = null;

        if (! in_array($kind, ['email', 'link'], true)) {
            throw AccessException::invalid(['kind' => lang('Access.invite.errKind')]);
        }

        if ($kind === 'email') {
            $email = Members::normalizeEmail((string) ($in['email'] ?? ''));

            if ($email === null) {
                throw AccessException::invalid(['email' => lang('Access.invite.errEmail')]);
            }
        }

        $scopes = $this->grants->validate(is_array($in['scopes'] ?? null) ? $in['scopes'] : []);

        if ($scopes === []) {
            throw AccessException::invalid(['scopes' => lang('Access.invite.errNoScope')]);
        }

        $expiry = (string) ($in['expiry'] ?? '7d');

        if (! array_key_exists($expiry, self::EXPIRIES)) {
            throw AccessException::invalid(['expiry' => lang('Access.invite.errExpiry')]);
        }

        $now     = Time::now()->getTimestamp();
        $maxUses = $kind === 'email' ? 1 : (array_key_exists('max_uses', $in) ? Members::positiveOrNull($in['max_uses']) : 1);

        if ($kind === 'link' && ($in['max_uses'] ?? 1) !== '' && $maxUses === null) {
            throw AccessException::invalid(['max_uses' => lang('Access.invite.errUses')]);
        }

        $grantExpires = Members::positiveOrNull($in['grant_expires_at'] ?? null);

        if ($grantExpires !== null && $grantExpires <= $now) {
            throw AccessException::invalid(['grant_expires_at' => lang('Access.invite.errGrantExpiry')]);
        }

        $limits = [
            'max_streams'       => Members::positiveOrNull($in['limits']['max_streams'] ?? null),
            'max_devices'       => Members::positiveOrNull($in['limits']['max_devices'] ?? null),
            'max_height'        => Members::positiveOrNull($in['limits']['max_height'] ?? null),
            'allow_transcoding' => ! empty($in['limits']['allow_transcoding']),
            'allow_download'    => ! empty($in['limits']['allow_download']),
            'max_age'           => Members::ageOrNull($in['limits']['max_age'] ?? null),
            'allow_unrated'     => (bool) ($in['limits']['allow_unrated'] ?? true),
        ];

        $token = Secrets::token();
        $this->db->table('invitations')->insert([
            'kind'             => $kind,
            'token_hash'       => Secrets::hmac('invitation', $token),
            'email'            => $email,
            'label'            => mb_substr(trim((string) ($in['label'] ?? '')), 0, 100),
            'created_by'       => $actorId,
            'expires_at'       => self::EXPIRIES[$expiry] === null ? null : $now + self::EXPIRIES[$expiry],
            'max_uses'         => $maxUses,
            'grant_expires_at' => $grantExpires,
            'scopes'           => json_encode($scopes, JSON_THROW_ON_ERROR),
            'limits'           => json_encode($limits, JSON_THROW_ON_ERROR),
            'created_at'       => $now,
        ]);
        $id = (int) $this->db->insertID();

        $this->audit->record('invitation.created', $actorId, address: $address, context: ['invitation' => $id, 'kind' => $kind]);

        return ['id' => $id, 'token' => $token, 'url' => self::url($token)];
    }

    public static function url(string $token): string
    {
        return rtrim((string) config('App')->baseURL, '/') . '/invite/' . $token;
    }

    /** @return array<string, mixed>|null the row, whatever its state */
    public function byToken(string $token): ?array
    {
        if (preg_match('/\A[A-Za-z0-9_-]{20,80}\z/', $token) !== 1) {
            return null;
        }

        return $this->db->table('invitations')->where('token_hash', Secrets::hmac('invitation', $token))->get()->getRowArray();
    }

    /** @return array<string, mixed>|null the row only while it can still be accepted */
    public function usable(string $token): ?array
    {
        $row = $this->byToken($token);

        return $row !== null && self::stateOf($row) === 'active' ? $row : null;
    }

    /** @param array<string, mixed> $row active, revoked, expired or used_up */
    public static function stateOf(array $row): string
    {
        if ($row['status'] === 'revoked') {
            return 'revoked';
        }

        if ($row['expires_at'] !== null && (int) $row['expires_at'] <= Time::now()->getTimestamp()) {
            return 'expired';
        }

        if ($row['max_uses'] !== null && (int) $row['uses'] >= (int) $row['max_uses']) {
            return 'used_up';
        }

        return 'active';
    }

    /**
     * What a recipient sees before anything is used. No email address of anyone else is shown in full.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public function preview(array $row, string $serverName): array
    {
        $out = [
            'kind'           => $row['kind'],
            'server_name'    => $serverName,
            'expires_at'     => $row['expires_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row['expires_at']),
            'grants_summary' => $this->summary($row),
        ];

        if ($row['kind'] === 'email') {
            $out['email_hint'] = self::hint((string) $row['email']);
        }

        return $out;
    }

    /** @return list<string> */
    public function summary(array $row): array
    {
        $out = [];

        foreach ((array) json_decode((string) $row['scopes'], true) as $s) {
            $out[] = $this->grants->describe($s['scope'], $s['scope_id']);
        }

        return $out;
    }

    public static function hint(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }

    /**
     * Accepts the invitation for an account, inside the caller's transaction. The remaining uses
     * and validity are checked in the very statement that consumes one, so two people racing for
     * the last use cannot both get it. The same account accepting again changes nothing.
     *
     * @return bool true when a new use was taken; false when this account had accepted already
     *
     * @throws AccessException invitation_not_found when it cannot be accepted any more
     */
    public function redeem(int $invitationId, int $userId): bool
    {
        $now = Time::now()->getTimestamp();

        $already = $this->db->table('invitation_redemptions')->where('invitation_id', $invitationId)->where('user_id', $userId)->countAllResults() > 0;
        $row     = $this->db->table('invitations')->where('id', $invitationId)->get()->getRowArray();

        if ($row === null || $row['status'] === 'revoked') {
            throw AccessException::make('invitation_not_found', 404);
        }

        if ($already) {
            return false;
        }

        $this->db->query(
            "UPDATE invitations SET uses = uses + 1
             WHERE id = ? AND status = 'active' AND (expires_at IS NULL OR expires_at > ?) AND (max_uses IS NULL OR uses < max_uses)",
            [$invitationId, $now],
        );

        if ($this->db->affectedRows() !== 1) {
            throw AccessException::make('invitation_not_found', 404);
        }

        $this->db->table('invitation_redemptions')->insert(['invitation_id' => $invitationId, 'user_id' => $userId, 'redeemed_at' => $now]);

        return true;
    }

    public function revoke(int $actorId, int $id, ?string $address = null): bool
    {
        $this->db->query(
            "UPDATE invitations SET status = 'revoked', revoked_at = ? WHERE id = ? AND status = 'active'",
            [Time::now()->getTimestamp(), $id],
        );
        $changed = $this->db->affectedRows() > 0;

        if ($changed) {
            $this->audit->record('invitation.revoked', $actorId, address: $address, context: ['invitation' => $id]);
        }

        return $changed;
    }

    /**
     * A new link for an email invitation that is still open. The previous link stops working.
     *
     * @return array{token: string, url: string, email: string}|null
     */
    public function rotate(int $actorId, int $id): ?array
    {
        $row = $this->db->table('invitations')->where('id', $id)->get()->getRowArray();

        if ($row === null || $row['kind'] !== 'email' || self::stateOf($row) !== 'active') {
            return null;
        }

        $token = Secrets::token();
        $this->db->table('invitations')->where('id', $id)->update([
            'token_hash'   => Secrets::hmac('invitation', $token),
            'last_sent_at' => Time::now()->getTimestamp(),
        ]);
        $this->audit->record('invitation.resent', $actorId, context: ['invitation' => $id]);

        return ['token' => $token, 'url' => self::url($token), 'email' => (string) $row['email']];
    }

    public function markSent(int $id): void
    {
        $this->db->table('invitations')->where('id', $id)->update(['last_sent_at' => Time::now()->getTimestamp()]);
    }

    /** @return list<array<string, mixed>> newest first, with state and usage */
    public function all(): array
    {
        $rows = $this->db->query('SELECT * FROM invitations ORDER BY id DESC LIMIT 500')->getResultArray();

        foreach ($rows as &$row) {
            $row['state']   = self::stateOf($row);
            $row['summary'] = $this->summary($row);
            $row['history'] = $this->db->query(
                'SELECT r.redeemed_at, a.email FROM invitation_redemptions r JOIN account_access a ON a.user_id = r.user_id WHERE r.invitation_id = ? ORDER BY r.id',
                [$row['id']],
            )->getResultArray();
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->table('invitations')->where('id', $id)->get()->getRowArray();
    }
}
