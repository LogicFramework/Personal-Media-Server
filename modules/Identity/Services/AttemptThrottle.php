<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Throttle\ThrottlerInterface;
use Modules\Identity\Config\Identity;

/**
 * Limits password guessing per client address, per username from one address
 * and, much higher, per username from everywhere: a stranger who knows a name
 * cannot lock its owner out from one address. Also limits connecting a device
 * with a code.
 */
class AttemptThrottle
{
    public function __construct(
        private readonly ThrottlerInterface $throttler,
        private readonly Identity $config,
    ) {
    }

    /**
     * Counts one attempt, or refuses it.
     *
     * @throws IdentityException
     */
    public function hit(string $username, string $address): void
    {
        // In this order: an address that is refused uses up nothing of the others.
        $this->consume($this->key('address', $address), $this->config->attemptsPerAddress);
        $this->consume($this->key('pair', $username . "\n" . $address), $this->config->attemptsPerUsername);
        $this->consume($this->key('username', $username), $this->config->attemptsPerUsernameGlobal);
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
        $this->consume('setup_address_' . hash('sha256', $address), $this->config->attemptsPerAddress);
    }

    /**
     * Counts one new pairing of an address, or refuses it.
     *
     * @throws IdentityException
     */
    public function hitPairingStart(string $address): void
    {
        $this->consume(
            'pairing_start_' . hash('sha256', $address),
            $this->config->pairingStartsPerAddress,
            $this->config->pairingStartWindowSeconds,
        );
    }

    /**
     * Counts one poll for a pairing's token, or refuses it.
     *
     * @throws IdentityException
     */
    public function hitPairingPoll(string $address): void
    {
        $this->consume(
            'pairing_poll_' . hash('sha256', $address),
            $this->config->pairingPollsPerAddress,
            $this->config->pairingPollWindowSeconds,
        );
    }

    /**
     * Refuses an account that has typed too many wrong pairing codes; counts nothing.
     *
     * @throws IdentityException
     */
    public function checkUserCode(int $userId): void
    {
        $this->consume('pairing_code_' . $userId, $this->config->wrongUserCodesPerAccount, cost: 0);
    }

    public function countWrongUserCode(int $userId): void
    {
        $this->throttler->check('pairing_code_' . $userId, $this->config->wrongUserCodesPerAccount, $this->config->attemptWindowSeconds);
    }

    /**
     * Forgets the failures of a username after a correct password.
     * The address keeps counting, so one valid account does not allow guessing others.
     */
    public function clear(string $username, string $address): void
    {
        foreach ([$this->key('pair', $username . "\n" . $address), $this->key('username', $username)] as $key) {
            $this->throttler->remove($key);
        }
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
