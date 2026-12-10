<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Config\Identity;
use SensitiveParameter;

/**
 * Account sign-in, sign-out, session timeouts and password re-confirmation.
 * Shield verifies passwords and records every sign-in attempt in auth_logins.
 */
class SignInService
{
    private const STARTED   = 'pms_signed_in_at';
    private const SEEN      = 'pms_seen_at';
    private const CONFIRMED = 'pms_password_confirmed_at';

    public function __construct(
        private readonly AttemptThrottle $throttle,
        private readonly Identity $config,
    ) {
    }

    /**
     * @throws IdentityException
     */
    public function signIn(string $username, #[SensitiveParameter] string $password, string $address): User
    {
        $username = mb_strtolower(trim($username));

        if ($username === '' || mb_strlen($username) > 30 || $password === '' || strlen($password) > 255) {
            throw IdentityException::invalidCredentials();
        }

        $this->throttle->hit($username, $address);

        $authenticator = $this->authenticator();

        if (! $authenticator->attempt(['username' => $username, 'password' => $password])->isOK()) {
            throw IdentityException::invalidCredentials();
        }

        $this->throttle->clear($username, $address);

        $now = Time::now()->getTimestamp();
        session()->set([self::STARTED => $now, self::SEEN => $now]);

        return $authenticator->getUser();
    }

    /**
     * The signed-in account, after enforcing bans and the idle and absolute timeouts.
     */
    public function currentUser(): ?User
    {
        $authenticator = $this->authenticator();

        if (! $authenticator->loggedIn()) {
            return null;
        }

        $user = $authenticator->getUser();
        $now  = Time::now()->getTimestamp();

        // A session without timestamps was not created here and counts as expired.
        if (
            $user->isBanned()
            || $now - (int) session(self::STARTED) > $this->config->sessionAbsoluteSeconds
            || $now - (int) session(self::SEEN) > $this->config->sessionIdleSeconds
            || (int) session(self::STARTED) <= $this->revokedAt((int) $user->id)
        ) {
            $this->signOut();

            return null;
        }

        session()->set(self::SEEN, $now);

        return $user;
    }

    /**
     * Ends the session. Shield fires the "logout" event, which other modules
     * use to revoke what belongs to the account's session.
     */
    public function signOut(): void
    {
        $this->authenticator()->logout();
    }

    /**
     * Ends every session the account has now, on all devices, at its next
     * request. When it is the account making this request, this session stays.
     */
    public function revokeSessions(int $userId): void
    {
        $now = Time::now()->getTimestamp();
        service('settings')->set(Identity::class . '.sessionsRevokedAt', $now, 'user:' . $userId);

        $authenticator = $this->authenticator();

        if ($authenticator->loggedIn() && (int) $authenticator->getUser()->id === $userId) {
            session()->set(self::STARTED, $now + 1);
        }
    }

    /** Removes what is stored about the sessions of a deleted account. */
    public function forgetSessions(int $userId): void
    {
        service('settings')->forget(Identity::class . '.sessionsRevokedAt', 'user:' . $userId);
    }

    /**
     * Sessions and device tokens of the account made at or before this moment
     * are over; 0 when none were ended.
     */
    public function revokedAt(int $userId): int
    {
        return (int) service('settings')->get(Identity::class . '.sessionsRevokedAt', 'user:' . $userId);
    }

    /**
     * @throws IdentityException
     */
    public function verifyPassword(User $user, #[SensitiveParameter] string $password, string $address): void
    {
        $this->throttle->hit((string) $user->username, $address);

        if (strlen($password) > 255 || ! service('passwords')->verify($password, (string) $user->getPasswordHash())) {
            throw IdentityException::invalidPassword();
        }

        $this->throttle->clear((string) $user->username, $address);
    }

    /**
     * @throws IdentityException
     */
    public function confirmPassword(User $user, #[SensitiveParameter] string $password, string $address): void
    {
        $this->verifyPassword($user, $password, $address);

        session()->regenerate(true);
        session()->set(self::CONFIRMED, Time::now()->getTimestamp());
    }

    public function isPasswordRecentlyConfirmed(): bool
    {
        return Time::now()->getTimestamp() - (int) session(self::CONFIRMED) <= $this->config->passwordConfirmationSeconds;
    }

    private function authenticator(): Session
    {
        /** @var Session $authenticator */
        $authenticator = auth('session')->getAuthenticator();

        return $authenticator;
    }
}
