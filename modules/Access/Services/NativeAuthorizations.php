<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Throttle\ThrottlerInterface;
use Modules\Identity\Services\DeviceService;
use Modules\Identity\Services\PairingService;

/**
 * Browser-assisted sign-in for an app (contract §6): reCAPTCHA, email codes and passwords run in
 * the user's external browser; the app polls for the result. The request is bound to the app's
 * transaction by `state` and PKCE (S256), so a copied code is useless without the verifier, and no
 * token ever travels in a URL.
 */
final class NativeAuthorizations
{
    public const EXPIRES_IN = 600;
    public const INTERVAL   = 5;
    private const ALPHABET  = 'BCDFGHJKLMNPQRSTVWXZ23456789';

    // Far above what the per-source limit lets a few sources hold: it only bounds the table.
    private const MAX_LIVE = 2000;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly ThrottlerInterface $throttler,
        private readonly DeviceService $devices,
        private readonly AppCredentials $credentials,
        private readonly Members $members,
    ) {
    }

    /**
     * @return array{device_code: string, authorization_url: string, expires_in: int, interval: int, state: string}
     *
     * @throws AccessException
     */
    public function start(string $name, string $platform, string $state, string $challenge, string $method, string $address): array
    {
        $errors = [];

        try {
            $name = $this->devices->checkDetails($name, $platform);
        } catch (\Throwable $e) {
            $errors['name'] = lang('Access.error.deviceDetails');
        }

        if (preg_match('/\A[A-Za-z0-9._~-]{16,128}\z/', $state) !== 1) {
            $errors['state'] = lang('Access.error.state');
        }

        if ($method !== 'S256' || preg_match('/\A[A-Za-z0-9_-]{43,128}\z/', $challenge) !== 1) {
            $errors['code_challenge'] = lang('Access.error.pkce');
        }

        if ($errors !== []) {
            throw AccessException::invalid($errors);
        }

        if (! $this->throttler->check('native_start_' . hash('sha256', ClientSource::of($address)), 10, 600, 1)) {
            throw AccessException::tooMany(max(1, $this->throttler->getTokenTime()));
        }

        $this->db->table('native_authorizations')->where('expires_at <=', Time::now()->getTimestamp())->delete();

        if ($this->db->table('native_authorizations')->countAllResults() >= self::MAX_LIVE) {
            throw AccessException::tooMany(60);
        }

        $deviceCode = Secrets::token(32);
        $userCode   = '';

        for ($i = 0; $i < 8; $i++) {
            $userCode .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        $now = Time::now()->getTimestamp();
        $this->db->table('native_authorizations')->insert([
            'device_code_hash' => Secrets::hmac('native-device', $deviceCode),
            'user_code_hash'   => hash('sha256', $userCode),
            'name'             => $name,
            'platform'         => $platform,
            'state'            => $state,
            'code_challenge'   => $challenge,
            'expires_at'       => $now + self::EXPIRES_IN,
            'ip'               => $address,
            'created_at'       => $now,
        ]);

        $shown = substr($userCode, 0, 4) . '-' . substr($userCode, 4);

        return [
            'device_code'       => $deviceCode,
            'authorization_url' => rtrim((string) config('App')->baseURL, '/') . '/app-signin?code=' . $shown,
            'expires_in'        => self::EXPIRES_IN,
            'interval'          => self::INTERVAL,
            'state'             => $state,
        ];
    }

    /**
     * What waits behind a user code, for the approval page; null when nothing does. Where and when
     * it was asked lets the person tell their own request from one somebody sent them a link to.
     *
     * @return array{name: string, platform: string, address: string, minutes_ago: int}|null
     */
    public function find(string $userCode): ?array
    {
        $row = $this->pending($userCode);

        return $row === null ? null : [
            'name'        => $row['name'],
            'platform'    => $row['platform'],
            'address'     => (string) $row['ip'],
            'minutes_ago' => intdiv(max(0, Time::now()->getTimestamp() - (int) $row['created_at']), 60),
        ];
    }

    public function decide(User $account, string $userCode, bool $approve): bool
    {
        $row = $this->pending($userCode);

        if ($row === null || ! $this->members->mayUse((int) $account->id)) {
            return false;
        }

        $this->db->query(
            "UPDATE native_authorizations SET status = ?, user_id = ?, decided_at = ? WHERE id = ? AND status = 'pending' AND expires_at > ?",
            [$approve ? 'approved' : 'denied', (int) $account->id, Time::now()->getTimestamp(), $row['id'], Time::now()->getTimestamp()],
        );

        return $this->db->affectedRows() === 1;
    }

    /**
     * @return array{state: string, credentials: array<string, mixed>}|array{status: string}
     *
     * @throws AccessException
     */
    public function token(string $deviceCode, string $verifier, string $address): array
    {
        if (! $this->throttler->check('native_poll_' . hash('sha256', $address), 120, 60, 1)) {
            throw AccessException::tooMany(max(1, $this->throttler->getTokenTime()));
        }

        $row = $this->db->table('native_authorizations')
            ->where('device_code_hash', Secrets::hmac('native-device', $deviceCode))->get()->getRowArray();

        if ($row === null || (int) $row['expires_at'] <= Time::now()->getTimestamp() || $row['status'] === 'used') {
            throw AccessException::make('expired', 410);
        }

        if ($row['status'] === 'pending') {
            return ['status' => 'authorization_pending'];
        }

        if ($row['status'] === 'denied') {
            $this->finish((int) $row['id']);

            throw AccessException::make('access_denied', 403);
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        if (! hash_equals((string) $row['code_challenge'], $computed)) {
            $this->finish((int) $row['id']);

            throw AccessException::make('pkce_mismatch', 400);
        }

        $userId = (int) $row['user_id'];

        if (! $this->members->mayUse($userId)) {
            $this->finish((int) $row['id']);

            throw AccessException::make('access_denied', 403);
        }

        // Given once: of two polls, one claims the row.
        $this->db->query("UPDATE native_authorizations SET status = 'used' WHERE id = ? AND status = 'approved'", [$row['id']]);

        if ($this->db->affectedRows() !== 1) {
            throw AccessException::make('expired', 410);
        }

        $account = service('accounts')->get($userId);
        $issued  = $this->credentials->issue($account, (string) $row['name'], (string) $row['platform'], false, $address);

        return ['state' => (string) $row['state'], 'credentials' => $issued];
    }

    private function finish(int $id): void
    {
        $this->db->query("UPDATE native_authorizations SET status = 'used' WHERE id = ?", [$id]);
    }

    /** @return array<string, mixed>|null */
    private function pending(string $userCode): ?array
    {
        $plain = strtoupper((string) preg_replace('/[\s-]+/', '', $userCode));

        if (preg_match('/\A[' . self::ALPHABET . ']{8}\z/', $plain) !== 1) {
            return null;
        }

        return $this->db->table('native_authorizations')
            ->where('user_code_hash', hash('sha256', $plain))->where('status', 'pending')
            ->where('expires_at >', Time::now()->getTimestamp())->get()->getRowArray();
    }
}
