<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use App\Support\Demo;
use CodeIgniter\Throttle\ThrottlerInterface;
use Modules\Identity\Config\Identity;

/**
 * Limits password guessing per client address, per username from one address
 * and, much higher, per username from everywhere: a stranger who knows a name
 * cannot lock its owner out from one address. Also limits connecting a device
 * with a code. An IPv6 address counts as its /64 network, which one host has
 * all of.
 *
 * Every visitor of the public demo signs in as the same account, so strangers
 * would use up its username counters: for that name only the address counts,
 * and so it does for wrong pairing codes.
 */
class AttemptThrottle
{
    /** Attempts one address may make at the demo account per window: visitors can share an address. */
    private const DEMO_ATTEMPTS_PER_ADDRESS = 60;

    /** Visits one address may have signed in by itself per window in the demo, where every one is a new session. */
    private const DEMO_ENTRIES_PER_ADDRESS = 30;

    /** New pairings of one IPv6 /48 per window in the demo: one host can have all its /64 networks. */
    private const DEMO_PAIRING_STARTS_PER_SITE = 30;

    public function __construct(
        private readonly ThrottlerInterface $throttler,
        private readonly Identity $config,
    ) {
    }

    /**
     * Counts one sign-in attempt, or refuses it.
     *
     * @param bool $known the password of this username worked from this address before: the
     *                    counter that strangers share does not apply, the others do
     *
     * @throws IdentityException
     */
    public function hit(string $username, string $address, bool $known = false): void
    {
        $this->count($username, $address, $known ? null : 'username');
    }

    /**
     * Counts one re-entry of the password by a signed-in account, or refuses it. Its counter for
     * all addresses is its own, so that failed sign-ins of strangers do not use it up.
     *
     * @throws IdentityException
     */
    public function hitConfirmation(string $username, string $address): void
    {
        $this->count($username, $address, 'confirm');
    }

    /**
     * Counts one guess at the setup code, or refuses it. Its own counter, per
     * address only: it collides with no username, and nobody elsewhere can use
     * it up (the code has 64 random bits).
     *
     * @throws IdentityException
     */
    public function hitSetup(string $address): void
    {
        $this->consume('setup_address_' . hash('sha256', $this->network($address)), $this->config->attemptsPerAddress);
    }

    /**
     * Counts one visitor of the public demo who is signed in without a form, or refuses it.
     *
     * @throws IdentityException
     */
    public function hitDemoEntry(string $address): void
    {
        $this->consume('demo_entry_' . hash('sha256', $this->network($address)), self::DEMO_ENTRIES_PER_ADDRESS);
    }

    /**
     * Counts one new pairing of an address, or refuses it.
     *
     * @throws IdentityException
     */
    public function hitPairingStart(string $address): void
    {
        $this->consume(
            'pairing_start_' . hash('sha256', $this->network($address)),
            $this->config->pairingStartsPerAddress,
            $this->config->pairingStartWindowSeconds,
        );

        $site = Demo::on() ? $this->site($address) : null;

        if ($site !== null) {
            $this->consume(
                'pairing_site_' . hash('sha256', $site),
                self::DEMO_PAIRING_STARTS_PER_SITE,
                $this->config->pairingStartWindowSeconds,
            );
        }
    }

    /**
     * Counts one poll for a pairing's token, or refuses it.
     *
     * @throws IdentityException
     */
    public function hitPairingPoll(string $address): void
    {
        $this->consume(
            'pairing_poll_' . hash('sha256', $this->network($address)),
            $this->config->pairingPollsPerAddress,
            $this->config->pairingPollWindowSeconds,
        );
    }

    /**
     * Counts one authenticator or recovery code from an address, or refuses it. Counted before the
     * challenge is looked up, so that guessing challenge tokens is limited too.
     *
     * @throws IdentityException
     */
    public function hitTwoFactorAddress(string $address): void
    {
        $this->consume('twofactor_address_' . hash('sha256', $this->network($address)), $this->config->twoFactorAttemptsPerAddress);
    }

    /**
     * Counts one code for an account from every address, or refuses it: new challenges (each needs
     * the first factor again) do not buy more guesses.
     *
     * @throws IdentityException
     */
    public function hitTwoFactorAccount(int $userId): void
    {
        $this->consume('twofactor_account_' . $userId, $this->config->twoFactorAttemptsPerAccount);
    }

    /**
     * Refuses an account that has typed too many wrong pairing codes; counts nothing.
     * In the public demo, a network that has.
     *
     * @throws IdentityException
     */
    public function checkUserCode(int $userId, string $address): void
    {
        $this->consume($this->userCodeKey($userId, $address), $this->config->wrongUserCodesPerAccount, cost: 0);
    }

    public function countWrongUserCode(int $userId, string $address): void
    {
        $this->throttler->check($this->userCodeKey($userId, $address), $this->config->wrongUserCodesPerAccount, $this->config->attemptWindowSeconds);
    }

    /**
     * Forgets the failures of a username after a correct password.
     * The address keeps counting, so one valid account does not allow guessing others.
     */
    public function clear(string $username, string $address): void
    {
        $pair = $this->key('pair', $username . "\n" . $this->network($address));

        foreach ([$pair, $this->key('username', $username), $this->key('confirm', $username)] as $key) {
            $this->throttler->remove($key);
        }
    }

    /** @param string|null $shared the counter of the username for all addresses, or none */
    private function count(string $username, string $address, ?string $shared): void
    {
        $address = $this->network($address);

        if (Demo::on() && mb_strtolower($username) === Demo::USERNAME) {
            // A counter of its own: its larger allowance does not carry over to other names.
            $this->consume($this->key('demo', $address), self::DEMO_ATTEMPTS_PER_ADDRESS);

            return;
        }

        // In this order: an address that is refused uses up nothing of the others.
        $this->consume($this->key('address', $address), $this->config->attemptsPerAddress);
        $this->consume($this->key('pair', $username . "\n" . $address), $this->config->attemptsPerUsername);

        if ($shared !== null) {
            $this->consume($this->key($shared, $username), $this->config->attemptsPerUsernameGlobal);
        }
    }

    private function userCodeKey(int $userId, string $address): string
    {
        return Demo::on()
            ? 'pairing_code_network_' . hash('sha256', $this->network($address))
            : 'pairing_code_' . $userId;
    }

    /** The /64 of an IPv6 address; anything else, IPv4 written as IPv6 too, as it is. */
    private function network(string $address): string
    {
        $bytes = $this->ipv6($address);

        return $bytes === null ? $address : bin2hex(substr($bytes, 0, 8)) . '/64';
    }

    /** The /48 of an IPv6 address, or null for anything else. */
    private function site(string $address): ?string
    {
        $bytes = $this->ipv6($address);

        return $bytes === null ? null : bin2hex(substr($bytes, 0, 6)) . '/48';
    }

    /** The bytes of an IPv6 address that is not IPv4 written as one. */
    private function ipv6(string $address): ?string
    {
        $bytes = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($address);

        return $bytes === false || str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff") ? null : $bytes;
    }

    private function consume(string $key, int $capacity, ?int $seconds = null, int $cost = 1): void
    {
        if (! $this->throttler->check($key, $capacity, $seconds ?? $this->config->attemptWindowSeconds, $cost)) {
            throw IdentityException::tooManyAttempts($this->throttler->getTokenTime());
        }
    }

    private function key(string $kind, string $value): string
    {
        return 'signin_' . $kind . '_' . hash('sha256', mb_strtolower($value));
    }
}
