<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\Throttle\ThrottlerInterface;
use Modules\Identity\Config\Identity;

/**
 * Limits password guessing per username and per client address.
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
        $this->consume($this->key('address', $address), $this->config->attemptsPerAddress);
        $this->consume($this->key('username', $username), $this->config->attemptsPerUsername);
    }

    /**
     * Forgets the failures of a username after a correct password.
     * The address keeps counting, so one valid account does not allow guessing others.
     */
    public function clear(string $username): void
    {
        $this->throttler->remove($this->key('username', $username));
    }

    private function consume(string $key, int $capacity): void
    {
        if (! $this->throttler->check($key, $capacity, $this->config->attemptWindowSeconds)) {
            throw IdentityException::tooManyAttempts($this->throttler->getTokenTime());
        }
    }

    private function key(string $kind, string $value): string
    {
        return 'signin_' . $kind . '_' . hash('sha256', mb_strtolower($value));
    }
}
