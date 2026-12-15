<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Entities\User;
use Config\AuthToken;
use Modules\Identity\Services\AuditLog;
use Modules\Identity\Services\DeviceService;

/**
 * Credentials of an app (contract §7): a one-hour access token (a device token) and a rotating,
 * revocable refresh token. Rotation is one conditional UPDATE, so of two concurrent refreshes with
 * the same token exactly one wins; the other gets `refresh_conflict` for 30 seconds and, after
 * that, a reuse is treated as theft and ends the device.
 */
final class AppCredentials
{
    public const ACCESS_TTL    = 3600;
    public const REUSE_GRACE   = 30;

    public function __construct(
        private readonly BaseConnection $db,
        private readonly DeviceService $devices,
        private readonly Members $members,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Opens a device for an account that proved who it is, with its first pair of credentials.
     *
     * @return array<string, mixed> the `credentials` document
     *
     * @throws AccessException when the account's device limit is reached
     */
    public function issue(User $account, string $name, string $platform, bool $paired, string $address): array
    {
        $this->assertDeviceLimit((int) $account->id);

        $issued = $this->devices->create($account, $name, $platform, $paired, $address);
        $this->shorten($issued->device->identityId);
        $refresh = $this->newRefresh($issued->device->id);

        return [
            'device'            => $issued->device,
            'access_token'      => $issued->token,
            'access_expires_in' => self::ACCESS_TTL,
            'refresh_token'     => $refresh,
        ];
    }

    /**
     * @return array{access_token: string, access_expires_in: int, refresh_token: string}
     *
     * @throws AccessException
     */
    public function refresh(string $refreshToken, string $address): array
    {
        $hash = Secrets::hmac('refresh', $refreshToken);
        $row  = $this->db->table('refresh_tokens')->where('token_hash', $hash)->get()->getRowArray();

        if ($row === null) {
            throw AccessException::make('invalid_refresh_token', 401);
        }

        $device = $this->db->table('devices')->where('id', $row['device_id'])->get()->getRowArray();

        if ($device === null) {
            throw AccessException::make('invalid_refresh_token', 401);
        }

        $userId = (int) $device['user_id'];
        $now    = Time::now()->getTimestamp();

        // A device ends after this long unused, also for its refresh token. Each refresh and
        // each request with the access token counts as use.
        $identity = $this->db->table('auth_identities')->select('last_used_at')->where('id', $device['identity_id'])->get()->getRowArray();
        $unused   = gmdate('Y-m-d H:i:s', $now - config(AuthToken::class)->unusedTokenLifetime);

        if (! isset($identity['last_used_at']) || $identity['last_used_at'] < $unused) {
            $this->devices->revoke($userId, (int) $device['id'], $address);

            throw AccessException::make('invalid_refresh_token', 401);
        }

        if ($row['status'] === 'rotated') {
            if ($now - (int) $row['rotated_at'] <= self::REUSE_GRACE) {
                throw AccessException::make('refresh_conflict', 409, retryAfter: 1);
            }

            $this->devices->revoke($userId, (int) $device['id'], $address);
            $this->audit->record('device.refresh_reuse', $userId, address: $address, context: ['device' => (int) $device['id']]);

            throw AccessException::make('refresh_reuse_detected', 401);
        }

        $state = $this->members->state($userId);

        if ($state !== 'active' && ! ($state === 'expired' && $this->members->isAdmin($userId))) {
            throw AccessException::make($state === 'suspended' ? 'account_suspended' : 'access_expired', 403);
        }

        $account = service('accounts')->get($userId);

        if ($account->isBanned() || (int) $device['created_at'] <= service('signIn')->revokedAt($userId)) {
            throw AccessException::make('invalid_refresh_token', 401);
        }

        $this->db->transBegin();

        try {
            $this->db->query("UPDATE refresh_tokens SET status = 'rotated', rotated_at = ? WHERE id = ? AND status = 'active'", [$now, $row['id']]);

            if ($this->db->affectedRows() !== 1) {
                throw AccessException::make('refresh_conflict', 409, retryAfter: 1);
            }

            $old = (int) $device['identity_id'];
            $new = $account->generateAccessToken((string) $device['name'])->toRawArray();

            $this->db->table('devices')->where('id', $device['id'])->update(['identity_id' => (int) $new['id']]);
            $this->db->table('auth_identities')->where('id', $old)->where('type', AccessTokens::ID_TYPE_ACCESS_TOKEN)->delete();
            $this->shorten((int) $new['id'], used: true);
            $refresh = $this->newRefresh((int) $device['id']);
            // Only the token just replaced is kept, to recognise its reuse.
            $this->db->query(
                "DELETE FROM refresh_tokens WHERE device_id = ? AND status = 'rotated' AND id != ?",
                [$device['id'], $row['id']],
            );
            $this->db->transCommit();
        } catch (\Throwable $e) {
            $this->db->transRollback();

            throw $e;
        }

        return ['access_token' => $new['raw_token'], 'access_expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh];
    }

    /** How many devices the account has; admins and unlimited members have no cap. */
    private function assertDeviceLimit(int $userId): void
    {
        $limit = $this->devices->reachedLimit($userId);

        if ($limit !== null) {
            throw AccessException::make('device_limit_reached', 409, ['limit' => $limit]);
        }
    }

    private function shorten(int $identityId, bool $used = false): void
    {
        $now = Time::now()->getTimestamp();
        $set = ['expires' => gmdate('Y-m-d H:i:s', $now + self::ACCESS_TTL)];

        if ($used) {
            $set['last_used_at'] = gmdate('Y-m-d H:i:s', $now);
        }

        $this->db->table('auth_identities')->where('id', $identityId)->update($set);
    }

    private function newRefresh(int $deviceId): string
    {
        $token = 'pms_rt_' . Secrets::token(32);
        $this->db->table('refresh_tokens')->insert([
            'device_id'  => $deviceId,
            'token_hash' => Secrets::hmac('refresh', $token),
            'created_at' => Time::now()->getTimestamp(),
        ]);

        return $token;
    }
}
