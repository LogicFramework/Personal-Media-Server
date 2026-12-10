<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Entities\User;
use Config\Auth;
use Config\AuthToken;
use SensitiveParameter;

/**
 * Apps and televisions with their own access tokens. Shield makes, hashes and
 * checks the token; the devices table says what it belongs to and may do. A
 * token ends after Config\AuthToken::$unusedTokenLifetime without use, and with
 * everything that ends the sessions of its account.
 */
class DeviceService
{
    /** Event, with the account id and the device id: a device's token was revoked. */
    public const REVOKED = 'device.revoked';

    public const SCOPE_VIEW = 'view';
    public const SCOPE_FULL = 'full';

    public const PLATFORMS = ['android', 'ios', 'google_tv', 'webos', 'tizen'];

    public const NAME_MAX_LENGTH = 60;

    /** Televisions only watch, however they signed in: anyone with the remote uses them. */
    private const VIEW_ONLY_PLATFORMS = ['google_tv', 'webos', 'tizen'];

    public function __construct(
        private readonly BaseConnection $db,
        private readonly SignInService $signIn,
        private readonly AuditLog $audit,
        private readonly AuthToken $config,
    ) {
    }

    /**
     * @param bool $paired signed in with a pairing code, which gives watching only
     *
     * @throws IdentityException
     */
    public function create(User $account, string $name, string $platform, bool $paired, ?string $address): IssuedDevice
    {
        $name   = trim($name);
        $errors = [];

        if (
            $name === ''
            || ! mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name) > self::NAME_MAX_LENGTH
            || preg_match('/\p{Cc}/u', $name) === 1
        ) {
            $errors['name'] = lang('Identity.error.deviceName', [self::NAME_MAX_LENGTH]);
        }

        if (! in_array($platform, self::PLATFORMS, true)) {
            $errors['platform'] = lang('Identity.error.platform');
        }

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        $scope = $paired || in_array($platform, self::VIEW_ONLY_PLATFORMS, true) ? self::SCOPE_VIEW : self::SCOPE_FULL;
        $now   = Time::now();

        $this->db->transException(true)->transStart();

        // The entity does not declare its id and raw token as properties.
        $token = $account->generateAccessToken($name)->toRawArray();

        // Signing in counts as use: a token never used afterwards ends too.
        $this->db->table($this->identities())
            ->where('id', $token['id'])
            ->update(['last_used_at' => $now->format('Y-m-d H:i:s')]);

        $this->db->table('devices')->insert([
            'user_id'     => (int) $account->id,
            'identity_id' => (int) $token['id'],
            'name'        => $name,
            'platform'    => $platform,
            'scope'       => $scope,
            'created_at'  => $now->getTimestamp(),
        ]);
        $id = (int) $this->db->insertID();

        $this->audit->record('device.added', (int) $account->id, address: $address, context: [
            'device'   => $id,
            'platform' => $platform,
            'scope'    => $scope,
        ]);

        $this->db->transComplete();

        return new IssuedDevice(
            Device::fromRow($this->rows()->where('devices.id', $id)->get()->getRowArray()),
            $token['raw_token'],
        );
    }

    /**
     * The account and device of a token that is still usable. Counts as use of it.
     *
     * @return array{0: User, 1: Device}|null
     */
    public function authenticate(#[SensitiveParameter] string $token): ?array
    {
        $authenticator = auth('tokens')->getAuthenticator();
        // Shield keeps the last alias asked for; later auth() calls must not use tokens.
        auth(config(Auth::class)->defaultAuthenticator);

        $result = $authenticator->check(['token' => $token]);

        if (! $result->isOK()) {
            return null;
        }

        /** @var User $account */
        $account = $result->extraInfo();

        if ($account->isBanned()) {
            return null;
        }

        $row = $this->rows()
            ->where('devices.identity_id', $account->currentAccessToken()->toRawArray()['id'])
            ->get()
            ->getRowArray();

        if ($row === null || (int) $row['created_at'] <= $this->signIn->revokedAt((int) $account->id)) {
            return null;
        }

        return [$account, Device::fromRow($row)];
    }

    /**
     * The devices of an account that can still sign in with their token.
     *
     * @return list<Device> oldest first
     */
    public function forAccount(int $userId): array
    {
        $unusedSince = Time::now()->subSeconds($this->config->unusedTokenLifetime)->format('Y-m-d H:i:s');

        $rows = $this->rows()
            ->where('devices.user_id', $userId)
            ->where('devices.created_at >', $this->signIn->revokedAt($userId))
            ->where('identity.last_used_at >=', $unusedSince)
            ->orderBy('devices.id')
            ->get()
            ->getResultArray();

        return array_map(Device::fromRow(...), $rows);
    }

    /**
     * Removes a device and its token.
     *
     * @return bool false when the account has no such device
     */
    public function revoke(int $userId, int $deviceId, ?string $address = null): bool
    {
        $this->db->transException(true)->transStart();

        $row = $this->db->table('devices')
            ->where('id', $deviceId)
            ->where('user_id', $userId)
            ->get()
            ->getRowArray();

        if ($row !== null) {
            $this->db->table('devices')->where('id', $deviceId)->delete();
            $this->db->table($this->identities())
                ->where('id', $row['identity_id'])
                ->where('type', AccessTokens::ID_TYPE_ACCESS_TOKEN)
                ->delete();
            $this->audit->record('device.revoked', $userId, address: $address, context: ['device' => $deviceId]);
        }

        $this->db->transComplete();

        if ($row === null) {
            return false;
        }

        // For what else belongs to the device, such as playback grants.
        Events::trigger(self::REVOKED, $userId, $deviceId);

        return true;
    }

    /**
     * @param array<string, mixed> $state
     */
    public function saveState(int $deviceId, array $state): void
    {
        $this->db->table('devices')
            ->where('id', $deviceId)
            ->update(['state' => json_encode((object) $state, JSON_THROW_ON_ERROR)]);
    }

    /** Devices with the last use of their token. */
    private function rows(): BaseBuilder
    {
        return $this->db->table('devices')
            ->select('devices.*, identity.last_used_at')
            ->join($this->identities() . ' identity', 'identity.id = devices.identity_id');
    }

    private function identities(): string
    {
        return config(Auth::class)->tables['identities'];
    }
}
