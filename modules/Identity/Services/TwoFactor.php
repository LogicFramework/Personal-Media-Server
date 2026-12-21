<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Config\Identity;
use RuntimeException;
use SensitiveParameter;

/**
 * Two-factor sign-in with an authenticator app (ACC-03, docs/SECURITY.md#two-factor-sign-in).
 *
 * An account turns it on by confirming a code of a new secret; from then on every sign-in that
 * would end in a session or a token stops after the first factor at a challenge, which only a
 * current authenticator code or an unused recovery code completes. The secret is sealed with the
 * installation key; recovery codes and challenge tokens are stored as keyed hashes; no code, secret
 * or token is ever logged or audited.
 */
final class TwoFactor
{
    /** How long the second step of one sign-in may take. */
    public const CHALLENGE_TTL = 300;

    /** Wrong codes that lock a challenge. */
    public const MAX_GUESSES = 5;

    public const RECOVERY_CODES = 10;

    /** An enrolment not confirmed within this time starts again with a new secret. */
    public const ENROLMENT_TTL = 900;

    /** Steps of 30 s accepted before and after the server's clock. */
    public const WINDOW = 1;

    /** Without 0, 1, i, l and o, which are read wrongly. */
    private const RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const RECOVERY_LENGTH = 10;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly AttemptThrottle $throttle,
        private readonly AuditLog $audit,
        private readonly Identity $config,
    ) {
    }

    /** Whether the account's role may turn it on (administrators in this version). */
    public function mayUse(User $user): bool
    {
        foreach ($this->config->twoFactorRoles as $role) {
            if ($user->inGroup($role)) {
                return true;
            }
        }

        return false;
    }

    public function isEnabled(int $userId): bool
    {
        return $this->db->table('two_factor_accounts')->where('user_id', $userId)->where('enabled_at IS NOT NULL', null, false)->countAllResults() > 0;
    }

    /**
     * @return array{enabled: bool, enabled_at: ?int, recovery_left: int}
     */
    public function status(int $userId): array
    {
        $row = $this->db->table('two_factor_accounts')->select('enabled_at')->where('user_id', $userId)->get()->getRowArray();
        $on  = $row !== null && $row['enabled_at'] !== null;

        return [
            'enabled'       => $on,
            'enabled_at'    => $on ? (int) $row['enabled_at'] : null,
            'recovery_left' => $on ? $this->db->table('two_factor_recovery_codes')->where('user_id', $userId)->where('used_at', null)->countAllResults() : 0,
        ];
    }

    /**
     * Makes a new secret for the account to put into its authenticator app. Nothing changes for
     * sign-in until a code of it is confirmed.
     *
     * @throws IdentityException
     */
    public function startEnrolment(User $user): void
    {
        if (! $this->mayUse($user)) {
            throw IdentityException::twoFactorNotAllowed();
        }

        if ($this->isEnabled((int) $user->id)) {
            throw IdentityException::twoFactorState();
        }

        $sealed = base64_encode((string) service('encrypter')->encrypt(random_bytes(20)));
        $this->db->table('two_factor_accounts')->where('user_id', (int) $user->id)->delete();
        $this->db->table('two_factor_accounts')->insert([
            'user_id'    => (int) $user->id,
            'secret'     => $sealed,
            'enabled_at' => null,
            'last_step'  => 0,
            'created_at' => Time::now()->getTimestamp(),
        ]);
    }

    /**
     * The enrolment waiting for its first code, to show: the secret in base32 and the otpauth link.
     *
     * @return array{secret: string, uri: string}|null
     */
    public function pendingEnrolment(User $user): ?array
    {
        $row = $this->pendingRow((int) $user->id);

        if ($row === null) {
            return null;
        }

        $secret = Totp::base32Encode($this->unseal((string) $row['secret']));
        $host   = (string) parse_url((string) config('App')->baseURL, PHP_URL_HOST);
        $label  = (string) $user->username . ($host === '' ? '' : '@' . $host);

        return ['secret' => $secret, 'uri' => Totp::uri('PMS', $label, $secret)];
    }

    /**
     * Turns two-factor sign-in on once a code of the new secret is typed, and gives the recovery
     * codes, which are shown this once.
     *
     * @return list<string>
     *
     * @throws IdentityException
     */
    public function confirmEnrolment(User $user, #[SensitiveParameter] string $code, string $address): array
    {
        $userId = (int) $user->id;
        $row    = $this->pendingRow($userId);

        if ($row === null || ! $this->mayUse($user)) {
            throw IdentityException::twoFactorState();
        }

        $this->throttle->hitTwoFactorAddress($address);
        $this->throttle->hitTwoFactorAccount($userId);

        $step = Totp::match($this->unseal((string) $row['secret']), self::compact($code), Time::now()->getTimestamp(), self::WINDOW);

        if ($step === null) {
            throw IdentityException::twoFactorInvalid(self::MAX_GUESSES);
        }

        $this->db->transStart();
        $this->db->table('two_factor_accounts')->where('user_id', $userId)->where('enabled_at', null)
            ->update(['enabled_at' => Time::now()->getTimestamp(), 'last_step' => $step]);
        $codes = $this->replaceRecoveryCodes($userId);
        $this->db->transComplete();

        $this->audit->record('two_factor.enabled', $userId, address: $address);

        return $codes;
    }

    /**
     * New recovery codes; the old ones stop working.
     *
     * @return list<string>
     *
     * @throws IdentityException
     */
    public function renewRecoveryCodes(User $user, string $address): array
    {
        if (! $this->isEnabled((int) $user->id)) {
            throw IdentityException::twoFactorState();
        }

        $this->db->transStart();
        $codes = $this->replaceRecoveryCodes((int) $user->id);
        $this->db->transComplete();

        $this->audit->record('two_factor.recovery_codes_renewed', (int) $user->id, address: $address);

        return $codes;
    }

    /**
     * Turns two-factor sign-in off: by the account itself, by another administrator or on the
     * command line ($by: self, admin, cli). Its secret, recovery codes and open challenges go.
     *
     * @return bool whether it was on
     */
    public function disable(int $userId, ?int $actorId, string $by, ?string $address): bool
    {
        $wasOn = $this->isEnabled($userId);

        $this->db->transStart();

        foreach (['two_factor_challenges', 'two_factor_recovery_codes', 'two_factor_accounts'] as $table) {
            $this->db->table($table)->where('user_id', $userId)->delete();
        }

        $this->db->transComplete();

        if ($wasOn) {
            $this->audit->record('two_factor.disabled', $actorId, address: $address, context: ['account' => $userId, 'by' => $by]);
        }

        return $wasOn;
    }

    /**
     * Opens the second step of a sign-in whose first factor was proven. The token goes to the
     * client (an app) or into the server session (a browser), never into a URL.
     *
     * @param array{kind?: string, name?: ?string, platform?: ?string} $client
     *
     * @return array{token: string, expires_in: int}
     */
    public function challenge(User $user, array $client, string $address): array
    {
        $now   = Time::now()->getTimestamp();
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $kind  = in_array($client['kind'] ?? 'browser', ['browser', 'app', 'device'], true) ? (string) ($client['kind'] ?? 'browser') : 'browser';

        $this->db->table('two_factor_challenges')->where('expires_at <', $now - 86_400)->delete();
        $this->db->table('two_factor_challenges')->insert([
            'token_hash'      => self::hmac('challenge', $token),
            'user_id'         => (int) $user->id,
            'client_kind'     => $kind,
            'client_name'     => isset($client['name']) ? mb_substr((string) $client['name'], 0, 100) : null,
            'client_platform' => isset($client['platform']) ? mb_substr((string) $client['platform'], 0, 30) : null,
            'ip'              => $address,
            'expires_at'      => $now + self::CHALLENGE_TTL,
            'created_at'      => $now,
        ]);

        return ['token' => $token, 'expires_in' => self::CHALLENGE_TTL];
    }

    /**
     * Completes the second step with an authenticator code (each step once) or an unused
     * recovery code. The caller then opens the session or issues the token for the client named
     * when the challenge was made.
     *
     * @return array{user: User, client: array{kind: string, name: ?string, platform: ?string}}
     *
     * @throws IdentityException
     */
    public function verify(string $token, #[SensitiveParameter] string $code, string $address): array
    {
        $this->throttle->hitTwoFactorAddress($address);

        if ($token === '' || strlen($token) > 100) {
            throw IdentityException::twoFactorExpired();
        }

        $hash = self::hmac('challenge', $token);
        $now  = Time::now()->getTimestamp();
        $row  = $this->db->table('two_factor_challenges')->where('token_hash', $hash)->get()->getRowArray();

        if ($row === null) {
            throw IdentityException::twoFactorExpired();
        }

        $userId = (int) $row['user_id'];
        $this->throttle->hitTwoFactorAccount($userId);

        // Count the guess first, atomically: parallel guesses cannot exceed the limit.
        $this->db->query(
            "UPDATE two_factor_challenges SET attempts = attempts + 1
             WHERE id = ? AND status = 'open' AND expires_at > ? AND attempts < ?",
            [$row['id'], $now, self::MAX_GUESSES],
        );

        if ($this->db->affectedRows() !== 1) {
            throw IdentityException::twoFactorExpired();
        }

        $user = auth()->getProvider()->findById($userId);

        // Turned off meanwhile (lost phone): the sign-in starts again and is not asked.
        if ($user === null || ! $this->isEnabled($userId)) {
            $this->db->table('two_factor_challenges')->where('id', $row['id'])->update(['status' => 'locked']);

            throw IdentityException::twoFactorExpired();
        }

        $method = $this->accept($userId, self::compact($code), $now);

        if ($method === null) {
            $left = max(0, self::MAX_GUESSES - ((int) $row['attempts'] + 1));

            if ($left === 0) {
                $this->db->table('two_factor_challenges')->where('id', $row['id'])->update(['status' => 'locked']);
                $this->audit->record('two_factor.locked', $userId, address: $address);
            }

            throw IdentityException::twoFactorInvalid($left);
        }

        $this->db->query("UPDATE two_factor_challenges SET status = 'used' WHERE id = ? AND status = 'open'", [$row['id']]);

        // The framework types affectedRows() as 1; with a concurrent use it is 0.
        if ($this->db->affectedRows() !== 1) { // @phpstan-ignore notIdentical.alwaysFalse
            throw IdentityException::twoFactorExpired();
        }

        $this->audit->record('two_factor.passed', $userId, address: $address, context: ['method' => $method]);

        return ['user' => $user, 'client' => [
            'kind'     => (string) $row['client_kind'],
            'name'     => $row['client_name'],
            'platform' => $row['client_platform'],
        ]];
    }

    /** @return string|null the method that matched: totp or recovery_code */
    private function accept(int $userId, string $code, int $now): ?string
    {
        if (preg_match('/\A\d{6}\z/', $code) === 1) {
            $row  = $this->db->table('two_factor_accounts')->where('user_id', $userId)->get()->getRowArray();
            $step = $row === null ? null : Totp::match($this->unseal((string) $row['secret']), $code, $now, self::WINDOW);

            if ($step === null) {
                return null;
            }

            // Each step once: a code seen (or an earlier one) is refused, also in a race.
            $this->db->query('UPDATE two_factor_accounts SET last_step = ? WHERE user_id = ? AND last_step < ? AND enabled_at IS NOT NULL', [$step, $userId, $step]);

            return $this->db->affectedRows() === 1 ? 'totp' : null;
        }

        $normal = self::normalizeRecovery($code);

        if ($normal === null) {
            return null;
        }

        $this->db->query(
            'UPDATE two_factor_recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at IS NULL',
            [$now, $userId, self::hmac('recovery', $userId . '|' . $normal)],
        );

        return $this->db->affectedRows() === 1 ? 'recovery_code' : null;
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(int $userId): array
    {
        $this->db->table('two_factor_recovery_codes')->where('user_id', $userId)->delete();
        $codes = [];

        while (count($codes) < self::RECOVERY_CODES) {
            $raw = '';

            for ($i = 0; $i < self::RECOVERY_LENGTH; $i++) {
                $raw .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
            }

            $codes[$raw] = substr($raw, 0, 5) . '-' . substr($raw, 5);
        }

        foreach (array_keys($codes) as $raw) {
            $this->db->table('two_factor_recovery_codes')->insert([
                'user_id'   => $userId,
                'code_hash' => self::hmac('recovery', $userId . '|' . $raw),
            ]);
        }

        return array_values($codes);
    }

    /** @return array<string, mixed>|null */
    private function pendingRow(int $userId): ?array
    {
        $row = $this->db->table('two_factor_accounts')->where('user_id', $userId)->where('enabled_at', null)->get()->getRowArray();

        return $row !== null && (int) $row['created_at'] > Time::now()->getTimestamp() - self::ENROLMENT_TTL ? $row : null;
    }

    private function unseal(string $sealed): string
    {
        return (string) service('encrypter')->decrypt((string) base64_decode($sealed, true));
    }

    /** What was typed, without the spaces an app shows inside a code. */
    private static function compact(string $code): string
    {
        return str_replace([' ', "\u{00A0}"], '', trim($code));
    }

    private static function normalizeRecovery(string $code): ?string
    {
        $code = strtolower(str_replace('-', '', $code));

        return strlen($code) === self::RECOVERY_LENGTH && strspn($code, self::RECOVERY_ALPHABET) === self::RECOVERY_LENGTH ? $code : null;
    }

    /** A keyed hash under a key derived from the installation key, as for other sign-in secrets. */
    private static function hmac(string $purpose, string $value): string
    {
        $key = (string) config('Encryption')->key;

        if ($key === '') {
            throw new RuntimeException('The installation has no encryption key.');
        }

        return hash_hmac('sha256', $value, hash_hkdf('sha256', $key, 32, 'pms.identity.two_factor.' . $purpose));
    }
}
