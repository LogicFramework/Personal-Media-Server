<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use App\Support\Demo;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Entities\User;
use Config\Auth;
use Config\AuthToken;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Apps and televisions with their own access tokens. Shield makes, hashes and
 * checks the token; the devices table says what it belongs to and may do. A
 * token ends after Config\AuthToken::$unusedTokenLifetime without use, and with
 * everything that ends the sessions of its account.
 */
class DeviceService
{
    /** Event, with a DeviceRevoked: a device's token was revoked. */
    public const REVOKED = 'device.revoked';

    public const SCOPE_VIEW = 'view';
    public const SCOPE_FULL = 'full';

    public const PLATFORMS = ['android', 'ios', 'google_tv', 'webos', 'tizen'];

    public const NAME_MAX_LENGTH = 60;

    /** Devices kept for the public demo's account; the longest unused go first. */
    public const DEMO_DEVICES = 5000;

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
        $name  = $this->checkDetails($name, $platform);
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

        if (Demo::on() && $account->username === Demo::USERNAME) {
            $this->removeLongestUnused((int) $account->id, self::DEMO_DEVICES);
        }

        return new IssuedDevice(
            Device::fromRow($this->rows()->where('devices.id', $id)->get()->getRowArray()),
            $token['raw_token'],
        );
    }

    /** Keeps an account at $keep devices: anyone may sign in to the public demo's, without end. */
    private function removeLongestUnused(int $userId, int $keep): void
    {
        $over = $this->rows()
            ->where('devices.user_id', $userId)
            ->orderBy('identity.last_used_at', 'DESC')
            ->orderBy('devices.id', 'DESC')
            ->limit($keep, $keep)
            ->get()
            ->getResultArray();

        foreach ($over as $row) {
            $this->revoke($userId, (int) $row['id']);
        }
    }

    /**
     * Whether a device may be called and be what the app says.
     *
     * @return string the name, trimmed
     *
     * @throws IdentityException
     */
    public function checkDetails(string $name, string $platform): string
    {
        $name   = trim($name);
        $errors = [];
        // U+200C and U+200D belong to words (Persian) and emoji, but show nothing by themselves.
        $visible = str_replace(["\u{200C}", "\u{200D}"], '', $name);

        if (
            trim($visible) === ''
            || ! mb_check_encoding($name, 'UTF-8')
            || mb_strlen($name) > self::NAME_MAX_LENGTH
            // Controls, format (invisible, reordering), private and unassigned characters.
            || preg_match('/[\p{Cc}\p{Cf}\p{Co}\p{Cn}]/u', $visible) === 1
        ) {
            $errors['name'] = lang('Identity.error.deviceName', [self::NAME_MAX_LENGTH]);
        }

        if (! in_array($platform, self::PLATFORMS, true)) {
            $errors['platform'] = lang('Identity.error.platform');
        }

        if ($errors !== []) {
            throw IdentityException::invalid($errors);
        }

        return $name;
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

        // An ended membership has no credential left, also one that never expires by itself.
        if ($account->isBanned() || ! $this->signIn->mayStillUse((int) $account->id)) {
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
     * The device limit of a member who has reached it; null when another device is allowed.
     * Administrators and accounts without a limit have none.
     */
    public function reachedLimit(int $userId): ?int
    {
        $row = $this->db->table('account_access')->select('max_devices')->where('user_id', $userId)->get()->getRowArray();

        if (! isset($row['max_devices']) || service('accounts')->isAdmin($userId)) {
            return null;
        }

        $limit = (int) $row['max_devices'];

        return count($this->forAccount($userId)) >= $limit ? $limit : null;
    }

    /**
     * Removes a device and its token.
     *
     * @param int|null $by the administrator who removes another account's device
     *
     * @return bool false when the account has no such device
     */
    public function revoke(int $userId, int $deviceId, ?string $address = null, ?int $by = null): bool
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
            $this->audit->record('device.revoked', $userId, address: $address, context: ['device' => $deviceId] + ($by === null ? [] : ['by' => $by]));
        }

        $this->db->transComplete();

        if ($row === null) {
            return false;
        }

        // For what else belongs to the device, such as playback grants.
        Events::trigger(self::REVOKED, new DeviceRevoked($userId, $deviceId));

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

    /**
     * Sets keys of a device's state in one statement, leaving the other keys as
     * the row has them now: requests of one device run in parallel.
     *
     * @param array<string, mixed> $values
     */
    public function setState(int $deviceId, array $values): void
    {
        if ($values === []) {
            return;
        }

        $this->updateState($deviceId, $this->assignments($values), '');
    }

    public function removeState(int $deviceId, string $key): void
    {
        $this->db->query(
            'UPDATE ' . $this->db->escapeIdentifiers($this->db->prefixTable('devices'))
            . ' SET state = json_remove(state, ?) WHERE id = ?',
            [$this->path($key), $deviceId],
        );
    }

    /**
     * Sets fields of the object under a state key, only while the fields in
     * $match still hold these values on the row.
     *
     * @param array<string, int|string> $match
     * @param array<string, mixed>      $values
     *
     * @return bool whether the row still matched
     */
    public function updateStateIf(int $deviceId, string $key, array $match, array $values): bool
    {
        $conditions = '';
        $binds      = [];

        foreach ($match as $field => $value) {
            $conditions .= ' AND json_extract(state, ?) = ?';
            array_push($binds, $this->path($key, $field), $value);
        }

        $sets = [];

        foreach ($values as $field => $value) {
            $sets[$this->path($key, $field)] = $value;
        }

        return $this->updateState($deviceId, $this->assignments($sets, false), $conditions, $binds);
    }

    /** Devices with the last use of their token. */
    private function rows(): BaseBuilder
    {
        return $this->db->table('devices')
            ->select('devices.*, identity.last_used_at')
            ->join($this->identities() . ' identity', 'identity.id = devices.identity_id');
    }

    /**
     * @param array{0: string, 1: list<mixed>} $assignments json_set arguments and their binds
     * @param list<mixed>                      $binds       for $conditions
     */
    private function updateState(int $deviceId, array $assignments, string $conditions, array $binds = []): bool
    {
        $this->db->query(
            'UPDATE ' . $this->db->escapeIdentifiers($this->db->prefixTable('devices'))
            . ' SET state = json_set(state' . $assignments[0] . ') WHERE id = ?' . $conditions,
            [...$assignments[1], $deviceId, ...$binds],
        );

        return $this->db->affectedRows() > 0;
    }

    /**
     * @param array<string, mixed> $values by state key, or by path when $keys is false
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function assignments(array $values, bool $keys = true): array
    {
        $sql   = '';
        $binds = [];

        foreach ($values as $name => $value) {
            $sql .= ', ?, json(?)';
            array_push($binds, $keys ? $this->path($name) : $name, json_encode($value, JSON_THROW_ON_ERROR));
        }

        return [$sql, $binds];
    }

    /** A JSON path to a state key, or to a field of the object under it. */
    private function path(string $key, ?string $field = null): string
    {
        foreach ([$key, $field ?? 'x'] as $name) {
            if (preg_match('/\A[a-z_]+\z/', $name) !== 1) {
                throw new InvalidArgumentException('A device state key is lowercase letters and underscores.');
            }
        }

        return '$.' . $key . ($field === null ? '' : '.' . $field);
    }

    private function identities(): string
    {
        return config(Auth::class)->tables['identities'];
    }
}
