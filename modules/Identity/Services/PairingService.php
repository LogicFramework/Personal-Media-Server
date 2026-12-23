<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use SensitiveParameter;

/**
 * Connecting a television with a code: it shows a short user code, someone
 * signed in approves it, and the television, which polls with its long device
 * code, collects a token that can only watch.
 */
class PairingService
{
    public const EXPIRES_IN = 600;

    /** Seconds a client waits between polls. */
    public const INTERVAL = 5;

    /** Pairings that may wait at the same time, from all addresses together. */
    public const MAX_LIVE = 1000;

    /** No vowels, so no words; no 0, 1, I or O, which look alike. */
    private const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ23456789';

    private const CODE_LENGTH = 8;

    private const PENDING  = 'pending';
    private const APPROVED = 'approved';
    private const DENIED   = 'denied';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly DeviceService $devices,
        private readonly SignInService $signIn,
        private readonly AttemptThrottle $throttle,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * @throws IdentityException
     */
    public function start(string $name, string $platform, string $address): Pairing
    {
        $this->throttle->hitPairingStart($address);

        $name       = $this->devices->checkDetails($name, $platform);
        $deviceCode = bin2hex(random_bytes(32));
        $userCode   = $this->randomCode();
        $now        = Time::now()->getTimestamp();

        $this->db->transException(true)->transStart();

        // Deleting first locks the database, so the count below stays true.
        $this->db->table('device_pairings')->where('expires_at <=', $now)->delete();
        $live = $this->db->table('device_pairings')
            ->select('count(*) AS total, min(expires_at) AS next')
            ->get()
            ->getRowArray();
        $full = (int) $live['total'] >= self::MAX_LIVE;

        if (! $full) {
            $this->db->table('device_pairings')->insert([
                'device_code_hash' => $this->hash($deviceCode),
                'user_code_hash'   => $this->hash($userCode),
                'name'             => $name,
                'platform'         => $platform,
                'expires_at'       => $now + self::EXPIRES_IN,
            ]);
        }

        $this->db->transComplete();

        if ($full) {
            throw IdentityException::tooManyAttempts((int) $live['next'] - $now);
        }

        return new Pairing($deviceCode, self::grouped($userCode), self::EXPIRES_IN, self::INTERVAL);
    }

    /**
     * A typed or linked user code as a television shows it; null when it
     * cannot be one. Says nothing about whether a pairing waits for it.
     */
    public static function asShown(#[SensitiveParameter] string $userCode): ?string
    {
        $code = self::plain($userCode);

        return preg_match('/\A[' . self::ALPHABET . ']{' . self::CODE_LENGTH . '}\z/', $code) === 1 ? self::grouped($code) : null;
    }

    /**
     * What asks to be connected with this code, for the signed-in account to
     * look at. A wrong code counts against that account; without one nothing
     * is looked up.
     *
     * @return array{name: string, platform: string}|null
     *
     * @throws IdentityException
     */
    public function find(#[SensitiveParameter] string $userCode, string $address): ?array
    {
        self::refuseEmailCode($userCode);

        $account = $this->signIn->currentUser();

        if ($account === null) {
            return null;
        }

        $row = $this->waiting((int) $account->id, $userCode, $address);

        return $row === null ? null : ['name' => $row['name'], 'platform' => $row['platform']];
    }

    /**
     * Connects the device to the account, or refuses it.
     *
     * @return bool false when no pairing waits for this code
     *
     * @throws IdentityException
     */
    public function decide(User $account, #[SensitiveParameter] string $userCode, bool $approve, string $address): bool
    {
        self::refuseEmailCode($userCode);

        if (! $this->signIn->mayStillUse((int) $account->id)) {
            throw IdentityException::pairingDenied();
        }

        $userId = (int) $account->id;
        $row    = $this->waiting($userId, $userCode, $address);

        if ($row === null) {
            return false;
        }

        $limit = $approve ? $this->devices->reachedLimit($userId) : null;

        if ($limit !== null) {
            throw IdentityException::deviceLimit($limit);
        }

        $this->db->transException(true)->transStart();

        $this->db->table('device_pairings')
            ->where('id', $row['id'])
            ->where('status', self::PENDING)
            ->where('expires_at >', Time::now()->getTimestamp())
            ->update([
                'status'     => $approve ? self::APPROVED : self::DENIED,
                'user_id'    => $userId,
                'decided_at' => Time::now()->getTimestamp(),
            ]);
        $decided = $this->db->affectedRows() === 1;

        if ($decided) {
            $this->audit->record($approve ? 'device.pairing_approved' : 'device.pairing_denied', $userId, address: $address, context: [
                'platform' => $row['platform'],
            ]);
        }

        $this->db->transComplete();

        return $decided;
    }

    /**
     * The television's poll. An approved pairing gives its token once.
     *
     * @throws IdentityException
     */
    public function redeem(#[SensitiveParameter] string $deviceCode, string $address): IssuedDevice|PairingState
    {
        $this->throttle->hitPairingPoll($address);

        $row = $this->db->table('device_pairings')
            ->where('device_code_hash', $this->hash($deviceCode))
            ->where('expires_at >', Time::now()->getTimestamp())
            ->get()
            ->getRowArray();

        return match ($row['status'] ?? null) {
            self::PENDING  => PairingState::Pending,
            self::DENIED   => PairingState::Denied,
            self::APPROVED => $this->issue($row, $address),
            default        => PairingState::Expired,
        };
    }

    /**
     * @param array<string, mixed> $row an approved pairing
     */
    private function issue(array $row, string $address): IssuedDevice|PairingState
    {
        $this->db->transException(true)->transStart();

        // Of two polls at once, only the one that removes the row gets a token.
        $this->db->table('device_pairings')
            ->where('id', $row['id'])
            ->where('status', self::APPROVED)
            ->where('expires_at >', Time::now()->getTimestamp())
            ->delete();

        if ($this->db->affectedRows() !== 1) {
            $result = PairingState::Expired;
        } else {
            $account = auth()->getProvider()->findById((int) $row['user_id']);

            // An approval ends with whatever ends the sessions of its account.
            $result = $account === null
                || $account->isBanned()
                || ! $this->signIn->mayStillUse((int) $account->id)
                || (int) $row['decided_at'] <= $this->signIn->revokedAt((int) $account->id)
                // Also here: several codes can be approved before any television collects.
                || $this->devices->reachedLimit((int) $account->id) !== null
                    ? PairingState::Denied
                    : $this->devices->create($account, $row['name'], $row['platform'], true, $address);
        }

        $this->db->transComplete();

        return $result;
    }

    /**
     * The pairing that waits for a decision under this code. Too many misses
     * refuse every code, also a right one, so guessing cannot go on.
     *
     * @return array<string, mixed>|null
     *
     * @throws IdentityException
     */
    private function waiting(int $userId, #[SensitiveParameter] string $userCode, string $address): ?array
    {
        $this->throttle->checkUserCode($userId, $address);

        $row = $this->db->table('device_pairings')
            ->where('user_code_hash', $this->hash(self::plain($userCode)))
            ->where('status', self::PENDING)
            ->where('expires_at >', Time::now()->getTimestamp())
            ->get()
            ->getRowArray();

        if ($row === null) {
            $this->throttle->countWrongUserCode($userId, $address);
        }

        return $row;
    }

    /**
     * A six-digit number is what an email sends to sign in; it is never a pairing code, so it
     * is refused before it is looked up or counted.
     *
     * @throws IdentityException
     */
    private static function refuseEmailCode(#[SensitiveParameter] string $userCode): void
    {
        if (preg_match('/\A\d{6}\z/', self::plain($userCode)) === 1) {
            throw IdentityException::pairingCodeInvalid();
        }
    }

    /** As people type it: any case, with or without the hyphen or spaces. */
    private static function plain(#[SensitiveParameter] string $userCode): string
    {
        return strtoupper((string) preg_replace('/[\s-]+/', '', $userCode));
    }

    private static function grouped(#[SensitiveParameter] string $code): string
    {
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    private function randomCode(): string
    {
        $code = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    private function hash(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', $code);
    }
}
