<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AuditLog;

/**
 * Host-only administrator recovery. When mail or the CAPTCHA is down, whoever can run a command on
 * the server (docker compose exec ... pms:admin:recovery <username>) gets a one-time, 15-minute
 * address that signs that administrator in without either. It is never sent anywhere and exists
 * nowhere but the terminal and, as a keyed hash, the database.
 */
final class Recovery
{
    public const TTL = 900;
    private const KEY = 'Access.recovery';

    public function __construct(private readonly AuditLog $audit)
    {
    }

    /** @throws AccessException when the account is not an administrator */
    public function issue(string $username): string
    {
        $user = auth()->getProvider()->findByCredentials(['username' => mb_strtolower(trim($username))]);

        if ($user === null || ! $user->inGroup('admin')) {
            throw AccessException::make('not_found', 404);
        }

        $token = Secrets::token(24);
        service('settings')->set(self::KEY, json_encode([
            'hash'    => Secrets::hmac('recovery', $token),
            'user_id' => (int) $user->id,
            'expires' => Time::now()->getTimestamp() + self::TTL,
        ], JSON_THROW_ON_ERROR));
        $this->audit->record('recovery.issued', (int) $user->id);

        return rtrim((string) config('App')->baseURL, '/') . '/recover/' . $token;
    }

    public function isValid(string $token): bool
    {
        return $this->current($token) !== null;
    }

    /** Spends the token; the caller signs the returned administrator in. */
    public function redeem(string $token): ?User
    {
        $state = $this->current($token);

        if ($state === null) {
            return null;
        }

        // One use: the entry is gone before anything else happens.
        service('settings')->forget(self::KEY);
        $user = auth()->getProvider()->findById((int) $state['user_id']);

        if ($user !== null) {
            $this->audit->record('recovery.used', (int) $user->id);
        }

        return $user;
    }

    /** @return array<string, mixed>|null */
    private function current(string $token): ?array
    {
        $raw = service('settings')->get(self::KEY);

        if (! is_string($raw) || $raw === '' || preg_match('/\A[A-Za-z0-9_-]{20,80}\z/', $token) !== 1) {
            return null;
        }

        $state = json_decode($raw, true);

        if (! is_array($state) || (int) $state['expires'] <= Time::now()->getTimestamp()) {
            return null;
        }

        return Secrets::equals((string) $state['hash'], Secrets::hmac('recovery', $token)) ? $state : null;
    }
}
