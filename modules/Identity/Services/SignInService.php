<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\LoginModel;
use LogicException;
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
        $username = $this->normalize($username, $password);

        $this->throttle->hit($username, $address);

        $authenticator = $this->authenticator();

        if (! $authenticator->attempt(['username' => $username, 'password' => $password])->isOK()) {
            throw IdentityException::invalidCredentials();
        }

        $this->throttle->clear($username, $address);

        $now = Time::now()->getTimestamp();
        $this->context()->set([self::STARTED => $now, self::SEEN => $now]);

        return $authenticator->getUser();
    }

    /**
     * Checks a username and password without signing in, for an app that asks
     * for a token. Throttled and recorded in auth_logins like signIn().
     *
     * @throws IdentityException
     */
    public function verifyCredentials(string $username, #[SensitiveParameter] string $password, string $address): User
    {
        $username = $this->normalize($username, $password);

        $this->throttle->hit($username, $address);

        $result = $this->authenticator()->check(['username' => $username, 'password' => $password]);
        /** @var User|null $user */
        $user = $result->isOK() ? $result->extraInfo() : null;
        // A banned account is told nothing more than a wrong password.
        $accepted = $user !== null && ! $user->isBanned();

        model(LoginModel::class)->recordLoginAttempt(
            Session::ID_TYPE_USERNAME,
            $username,
            $accepted,
            $address,
            (string) service('request')->getUserAgent(),
            $user?->id,
        );

        if ($user === null || ! $accepted) {
            throw IdentityException::invalidCredentials();
        }

        $this->throttle->clear($username, $address);

        return $user;
    }

    /**
     * The signed-in account, after enforcing bans and the idle and absolute timeouts.
     * For a device: the account of its token, which the device filter checked.
     */
    public function currentUser(): ?User
    {
        $device = $this->context()->device();

        if ($device !== null) {
            $user = $this->tokens()->getUser();

            // Ended during this request, for instance by a ban.
            if ($user === null || $user->isBanned() || $device->createdAt <= $this->revokedAt((int) $user->id)) {
                return null;
            }

            return $user;
        }

        $authenticator = $this->authenticator();

        if (! $authenticator->loggedIn()) {
            return null;
        }

        $user    = $authenticator->getUser();
        $now     = Time::now()->getTimestamp();
        $context = $this->context();

        // A session without timestamps was not created here and counts as expired.
        if (
            $user->isBanned()
            || $now - (int) $context->get(self::STARTED) > $this->config->sessionAbsoluteSeconds
            || $now - (int) $context->get(self::SEEN) > $this->config->sessionIdleSeconds
            || (int) $context->get(self::STARTED) <= $this->revokedAt((int) $user->id)
        ) {
            $this->signOut();

            return null;
        }

        $context->set([self::SEEN => $now]);

        return $user;
    }

    /**
     * Ends the session. Shield fires the "logout" event, which other modules
     * use to revoke what belongs to the account's session. A device signing
     * out is revoked, with its token.
     */
    public function signOut(): void
    {
        $device = $this->context()->device();

        if ($device === null) {
            $this->authenticator()->logout();

            return;
        }

        service('devices')->revoke($device->userId, $device->id, service('request')->getIPAddress());
        $this->tokens()->logout();
    }

    /**
     * Ends every session the account has now, on all devices, at its next
     * request. When it is the account making this request in a browser, this
     * session stays; a device token of the account ends too.
     */
    public function revokeSessions(int $userId): void
    {
        $now = Time::now()->getTimestamp();
        service('settings')->set(Identity::class . '.sessionsRevokedAt', $now, 'user:' . $userId);

        $context = $this->context();

        if ($context->device() !== null) {
            return;
        }

        $authenticator = $this->authenticator();

        if ($authenticator->loggedIn() && (int) $authenticator->getUser()->id === $userId) {
            $context->set([self::STARTED => $now + 1]);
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

        $context = $this->context();
        $context->renew();
        $context->set([self::CONFIRMED => Time::now()->getTimestamp()]);
    }

    /** Per browser session, or per device. */
    public function isPasswordRecentlyConfirmed(): bool
    {
        return Time::now()->getTimestamp() - (int) $this->context()->get(self::CONFIRMED) <= $this->config->passwordConfirmationSeconds;
    }

    /**
     * @throws IdentityException
     */
    private function normalize(string $username, #[SensitiveParameter] string $password): string
    {
        $username = mb_strtolower(trim($username));

        if ($username === '' || mb_strlen($username) > 30 || $password === '' || strlen($password) > 255) {
            throw IdentityException::invalidCredentials();
        }

        return $username;
    }

    /**
     * Asking Shield for the session authenticator selects it for the rest of the
     * request, so auth()->user() would answer with the cookie's account.
     */
    private function authenticator(): Session
    {
        if ($this->context()->device() !== null) {
            throw new LogicException('A device request never uses the session authenticator.');
        }

        /** @var Session $authenticator */
        $authenticator = auth('session')->getAuthenticator();

        return $authenticator;
    }

    /** Also keeps the token authenticator selected for the rest of a device's request. */
    private function tokens(): AccessTokens
    {
        /** @var AccessTokens $authenticator */
        $authenticator = auth('tokens')->getAuthenticator();

        return $authenticator;
    }

    /** Reached at call time: the context belongs to the request, not to this service. */
    private function context(): ClientContext
    {
        return service('clientContext');
    }
}
