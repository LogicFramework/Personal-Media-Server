<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Modules\Catalog\Services\AgeRatings;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\AuditLog;
use Modules\Identity\Services\SignInService;

/**
 * Accounts as the access model sees them: a verified email, a status, an expiry and limits.
 * Members exist only through an invitation; they have no password.
 */
final class Members
{
    public const LIMIT_KEYS = ['max_streams', 'max_devices', 'max_height', 'allow_transcoding', 'allow_download', 'max_age', 'allow_unrated'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AuditLog $audit,
        private readonly SignInService $signIn,
    ) {
    }

    public static function normalizeEmail(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        // Quoted local parts and address literals are valid to PHP, but the mail library reads the
        // commas and angle brackets inside them as more, or other, recipients.
        if (
            $email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false
            || preg_match('/[\s"(),:;<>\[\]\\\\]/', $email) === 1
        ) {
            return null;
        }

        return $email;
    }

    /** @return array<string, mixed>|null */
    public function byEmail(string $email): ?array
    {
        return $this->db->table('account_access')->where('email', $email)->get()->getRowArray();
    }

    /** @return array<string, mixed>|null */
    public function byUser(int $userId): ?array
    {
        return $this->db->table('account_access')->where('user_id', $userId)->get()->getRowArray();
    }

    /** The address the person can receive mail at; null while the account only has a placeholder. */
    public function realEmail(int $userId): ?string
    {
        $email = (string) ($this->byUser($userId)['email'] ?? '');

        return $email === '' || str_ends_with($email, '@pms.invalid') ? null : $email;
    }

    /**
     * Corrects the address an account signs in with. An administrator states it (and vouches for
     * it), so the account is marked verified; codes already sent to the old address stop working.
     *
     * @throws AccessException
     */
    public function changeEmail(int $actorId, int $userId, string $email, ?string $address = null): void
    {
        $clean = self::normalizeEmail($email);

        if ($clean === null) {
            throw AccessException::invalid(['email' => lang('Access.error.email')]);
        }

        $row = $this->byUser($userId);

        if ($row === null) {
            throw AccessException::make('not_found', 404);
        }

        $other = $this->byEmail($clean);

        if ($other !== null && (int) $other['user_id'] !== $userId) {
            throw AccessException::invalid(['email' => lang('Access.error.email_taken')]);
        }

        $this->db->transStart();
        $this->db->table('account_access')->where('user_id', $userId)->update(['email' => $clean, 'email_verified_at' => time()]);
        $this->db->table('login_challenges')->where('email', (string) $row['email'])->where('status', 'open')->update(['status' => 'dead']);
        $this->db->transComplete();

        $this->audit->record('member.email_changed', $actorId, address: $address, context: ['account' => $userId]);
    }

    /** active, suspended or expired. */
    public function state(int $userId): string
    {
        $row = $this->byUser($userId);

        if ($row === null) {
            return 'active';
        }

        if ($row['status'] === 'suspended') {
            return 'suspended';
        }

        if ($row['access_expires_at'] !== null && (int) $row['access_expires_at'] <= Time::now()->getTimestamp()) {
            return 'expired';
        }

        return 'active';
    }

    public function isAdmin(int $userId): bool
    {
        return service('accounts')->isAdmin($userId);
    }

    /**
     * Whether the account may open a session now. Administrators are bound by suspension only.
     */
    /**
     * The limits of one account. Administrators have none; a member without a stored row (an
     * account older than the access tables) has the defaults: nothing capped, no transcoding, no
     * download, no age limit.
     *
     * @return array{max_streams: int|null, max_devices: int|null, max_height: int|null, allow_transcoding: bool, allow_download: bool, max_age: int|null, allow_unrated: bool}
     */
    public function limitsOf(int $userId): array
    {
        if ($this->isAdmin($userId)) {
            return ['max_streams' => null, 'max_devices' => null, 'max_height' => null, 'allow_transcoding' => true, 'allow_download' => true, 'max_age' => null, 'allow_unrated' => true];
        }

        $row = $this->byUser($userId);

        return [
            'max_streams'       => isset($row['max_streams']) ? (int) $row['max_streams'] : null,
            'max_devices'       => isset($row['max_devices']) ? (int) $row['max_devices'] : null,
            'max_height'        => isset($row['max_height']) ? (int) $row['max_height'] : null,
            'allow_transcoding' => (bool) ($row['allow_transcoding'] ?? false),
            'allow_download'    => (bool) ($row['allow_download'] ?? false),
            'max_age'           => isset($row['max_age']) ? (int) $row['max_age'] : null,
            'allow_unrated'     => (bool) ($row['allow_unrated'] ?? true),
        ];
    }

    public function mayUse(int $userId): bool
    {
        $state = $this->state($userId);

        return $state === 'active' || ($state === 'expired' && $this->isAdmin($userId));
    }

    /**
     * A new member for a verified email. Runs inside the caller's transaction.
     *
     * @param array<string, mixed> $limits see LIMIT_KEYS
     */
    public function create(string $email, array $limits, ?int $invitedBy): User
    {
        $users = auth()->getProvider();
        $local = (string) preg_replace('/[^a-z0-9.]+/', '', strtok($email, '@') ?: 'member');
        $local = $local === '' ? 'member' : mb_substr($local, 0, 22);
        $name  = $local;

        for ($i = 0; $users->withDeleted()->where('username', $name)->first() !== null; $i++) {
            $name = $local . random_int(100, 99999);
        }

        $user = new User(['username' => $name, 'email' => $email, 'active' => true]);
        // Nobody knows this password: members sign in with email codes only.
        $user->password = bin2hex(random_bytes(24));

        $users->save($user);
        $saved = $users->findById($users->getInsertID());
        $saved->addGroup(AccountService::ROLE_MEMBER);

        $now = Time::now()->getTimestamp();
        $this->db->table('account_access')->insert([
            'user_id'           => (int) $saved->id,
            'email'             => $email,
            'email_verified_at' => $now,
            'max_streams'       => $limits['max_streams'] ?? null,
            'max_devices'       => $limits['max_devices'] ?? null,
            'max_height'        => $limits['max_height'] ?? null,
            'allow_transcoding' => empty($limits['allow_transcoding']) ? 0 : 1,
            'allow_download'    => empty($limits['allow_download']) ? 0 : 1,
            'max_age'           => self::ageOrNull($limits['max_age'] ?? null),
            'allow_unrated'     => ($limits['allow_unrated'] ?? true) ? 1 : 0,
            'access_expires_at' => $limits['access_expires_at'] ?? null,
            'invited_by'        => $invitedBy,
            'created_at'        => $now,
        ]);

        $this->ensureIdentity((int) $saved->id, $local);
        $this->audit->record('member.created', (int) $saved->id, context: ['by' => $invitedBy]);

        return $saved;
    }

    /** The one identity of an account; created with the account, here for older rows. */
    public function ensureIdentity(int $userId, ?string $name = null): void
    {
        if ($this->db->table('profiles')->where('user_id', $userId)->countAllResults() > 0) {
            return;
        }

        if ($name === null) {
            $name = (string) ($this->db->table('users')->select('username')->where('id', $userId)->get()->getRowArray()['username'] ?? 'member');
        }

        $this->db->query(
            'INSERT OR IGNORE INTO profiles (user_id, name, avatar, locale) VALUES (?, ?, ?, ?)',
            [$userId, mb_substr($name, 0, 30) ?: 'member', 'fox', config('App')->defaultLocale],
        );
    }

    public function markEmailVerified(int $userId): void
    {
        $this->db->table('account_access')->where('user_id', $userId)->where('email_verified_at', null)
            ->update(['email_verified_at' => Time::now()->getTimestamp()]);
    }

    /**
     * Stops all access at once: sessions, devices and playback end at their next request.
     * A link or invitation cannot undo it; only this class's unsuspend() does.
     */
    public function suspend(int $actorId, int $userId, ?string $address = null): void
    {
        $this->db->table('account_access')->where('user_id', $userId)
            ->update(['status' => 'suspended', 'suspended_at' => Time::now()->getTimestamp()]);
        $this->signIn->revokeSessions($userId);
        $this->endSessions($userId);
        $this->audit->record('member.suspended', $actorId, address: $address, context: ['account' => $userId]);
    }

    public function unsuspend(int $actorId, int $userId, ?string $address = null): void
    {
        $this->db->table('account_access')->where('user_id', $userId)
            ->update(['status' => 'active', 'suspended_at' => null]);
        $this->audit->record('member.unsuspended', $actorId, address: $address, context: ['account' => $userId]);
    }

    /** @param array<string, mixed> $limits */
    public function setLimits(int $actorId, int $userId, array $limits, ?int $accessExpiresAt, ?string $address = null): void
    {
        $this->db->table('account_access')->where('user_id', $userId)->update([
            'max_streams'       => self::positiveOrNull($limits['max_streams'] ?? null),
            'max_devices'       => self::positiveOrNull($limits['max_devices'] ?? null),
            'max_height'        => self::positiveOrNull($limits['max_height'] ?? null),
            'allow_transcoding' => empty($limits['allow_transcoding']) ? 0 : 1,
            'allow_download'    => empty($limits['allow_download']) ? 0 : 1,
            'max_age'           => self::ageOrNull($limits['max_age'] ?? null),
            'allow_unrated'     => ($limits['allow_unrated'] ?? true) ? 1 : 0,
            'access_expires_at' => $accessExpiresAt,
        ]);
        $this->audit->record('member.limits_changed', $actorId, address: $address, context: ['account' => $userId]);
    }

    /** Ends what a suspended or expired account holds: browser sessions, app credentials and playback. */
    public function endSessions(int $userId): void
    {
        $now = Time::now()->getTimestamp();
        $this->db->table('web_sessions')->where('user_id', $userId)->where('revoked_at', null)->update(['revoked_at' => $now]);

        foreach (service('devices')->forAccount($userId) as $device) {
            service('devices')->revoke($userId, $device->id);
        }
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->db->query(
            "SELECT a.*, u.username, (SELECT 1 FROM auth_groups_users g WHERE g.user_id = u.id AND g.\"group\" = 'admin') AS is_admin,
                    (SELECT MAX(last_used_at) FROM web_sessions w WHERE w.user_id = u.id) AS web_last
             FROM account_access a JOIN users u ON u.id = a.user_id WHERE u.deleted_at IS NULL ORDER BY lower(a.email)",
        )->getResultArray();
    }

    /**
     * A maximum age as stored: one of AgeRatings::LIMITS, or null for none. The forms refuse
     * anything else before it gets here; a value that still is not one is never taken for "none".
     *
     * @throws AccessException for a value that is not a maximum age
     */
    public static function ageOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $age = is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : -1;

        if (! in_array($age, AgeRatings::LIMITS, true)) {
            throw AccessException::invalid(['max_age' => lang('AccessAdmin.invite.errAge')]);
        }

        return $age;
    }

    public static function positiveOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }

        $n = (int) $value;

        return $n > 0 ? $n : null;
    }
}
