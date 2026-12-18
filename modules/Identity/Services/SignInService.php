<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Shield\Models\LoginModel;
use Config\Auth;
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

    private const WEB = 'pms_web_session';

    public function __construct(
        private readonly AttemptThrottle $throttle,
        private readonly Identity $config,
        private readonly ?WebSessions $web = null,
    ) {
    }

    /**
     * Opens the browser session of an account whose identity was proven some other way: an email
     * code or an administrator's password. The session id is renewed, and the server-side register
     * decides when it ends (six calendar months).
     *
     * @return int the moment the sign-in ends
     */
    public function startSession(User $user, string $address, string $name = 'Browser'): int
    {
        $this->authenticator()->login($user);
        $this->context()->renew();

        return $this->register($user, $address, $name);
    }

    private function register(User $user, string $address, string $name = 'Browser'): int
    {
        $now     = Time::now()->getTimestamp();
        $started = $this->web()->start((int) $user->id, $address, $name);
        $this->context()->set([self::STARTED => $now, self::SEEN => $now, self::WEB => $started['token']]);

        return $started['expires_at'];
    }

    /** The end of the current browser sign-in, or null. */
    public function sessionEndsAt(): ?int
    {
        $token = $this->context()->get(self::WEB);

        return is_string($token) ? $this->web()->expiresAt($token) : null;
    }

    /** The register row of this browser session, or 0. */
    public function currentWebSessionId(): int
    {
        $token = $this->context()->get(self::WEB);

        return is_string($token) ? $this->web()->idOf($token) : 0;
    }

    private function web(): WebSessions
    {
        return $this->web ?? new WebSessions(db_connect());
    }

    /**
     * @throws IdentityException
     */
    public function signIn(string $username, #[SensitiveParameter] string $password, string $address): User
    {
        $username = $this->normalize($username, $password);

        $this->throttle->hit($username, $address, $this->hasSignedInFrom($username, $address));

        $authenticator = $this->authenticator();

        if (! $authenticator->attempt(['username' => $username, 'password' => $password])->isOK()) {
            throw IdentityException::invalidCredentials();
        }

        $this->throttle->clear($username, $address);

        $user = $authenticator->getUser();
        $this->register($user, $address);

        return $user;
    }

    /** Suspension and access expiry end browser sessions and device tokens at the next request. */
    public function mayStillUse(int $userId): bool
    {
        $row = db_connect()->table('account_access')->select('status, access_expires_at')->where('user_id', $userId)->get()->getRowArray();

        if ($row === null) {
            return true;
        }

        if ($row['status'] === 'suspended') {
            return false;
        }

        return $row['access_expires_at'] === null
            || (int) $row['access_expires_at'] > Time::now()->getTimestamp()
            || service('accounts')->isAdmin($userId);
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

        $this->throttle->hit($username, $address, $this->hasSignedInFrom($username, $address));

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
     * The account of this request's session or token without enforcing timeouts, for choosing a
     * language before the filters have judged the request. Never use it to authorize anything.
     */
    public function peekUser(): ?User
    {
        if ($this->context()->device() !== null) {
            return $this->tokens()->getUser();
        }

        $authenticator = $this->authenticator();

        return $authenticator->loggedIn() ? $authenticator->getUser() : null;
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
            if (
                $user === null || $user->isBanned() || $device->createdAt <= $this->revokedAt((int) $user->id)
                || ! $this->mayStillUse((int) $user->id)
            ) {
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

        $token = $context->get(self::WEB);

        // A session without a live register row was not created here (or was ended) and counts as
        // expired. The register enforces the six calendar months; the idle limit is only a safety net.
        if (
            $user->isBanned()
            || ! is_string($token)
            || ! $this->web()->touch($token, (int) $user->id)
            || $now - (int) $context->get(self::SEEN) > $this->config->sessionIdleSeconds
            || (int) $context->get(self::STARTED) <= $this->revokedAt((int) $user->id)
            || ! $this->mayStillUse((int) $user->id)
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
            $token = $this->context()->get(self::WEB);

            if (is_string($token)) {
                $this->web()->end($token);
            }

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
        $this->throttle->hitConfirmation((string) $user->username, $address);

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
        if (! $this->config->askPasswordAgain) {
            return true;
        }

        return Time::now()->getTimestamp() - (int) $this->context()->get(self::CONFIRMED) <= $this->config->passwordConfirmationSeconds;
    }

    private function hasSignedInFrom(string $username, string $address): bool
    {
        return db_connect()->table(config(Auth::class)->tables['logins'])
            ->where(['id_type' => Session::ID_TYPE_USERNAME, 'identifier' => $username, 'ip_address' => $address, 'success' => 1])
            ->countAllResults() > 0;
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
