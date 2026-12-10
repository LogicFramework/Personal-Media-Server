<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Config\Identity;

/**
 * The profile selected for this session, or for this device. It lives in the
 * server session or on the device row only; no request parameter can name it.
 */
class ActiveProfile
{
    private const SESSION_KEY = 'pms_profile';
    public const COOKIE       = 'pms_profile';

    public function __construct(
        private readonly ProfileService $profiles,
        private readonly Identity $config,
    ) {
    }

    /**
     * The active profile, or null when none is selected or it must be unlocked again.
     */
    public function current(User $account): ?Profile
    {
        $state = $this->context()->get(self::SESSION_KEY);

        if (! is_array($state) || $state['user_id'] !== (int) $account->id) {
            return null;
        }

        try {
            $profile = $this->profiles->get($account, $state['profile_id']);
        } catch (IdentityException) {
            $this->clear();

            return null;
        }

        $expired = $profile->hasPin()
            && Time::now()->getTimestamp() - $state['seen_at'] > $this->config->profileIdleSeconds;

        // A PIN added or changed elsewhere also locks this session.
        if ($expired || $state['pin_mark'] !== $this->pinMark($profile)) {
            $this->clear();

            return null;
        }

        // Only while it is still the selection: a request that started before
        // another profile was selected, or before a lock, must not restore it.
        $this->context()->updateIf(
            self::SESSION_KEY,
            ['profile_id' => $profile->id, 'pin_mark' => $state['pin_mark']],
            ['locale' => $profile->locale, 'seen_at' => Time::now()->getTimestamp()],
        );

        return $profile;
    }

    /**
     * The interface language last used by a profile of this account in this session.
     * Reading it does not keep a protected profile unlocked.
     */
    public function sessionLocale(): ?string
    {
        $state = $this->context()->get(self::SESSION_KEY);

        return is_array($state) ? ($state['locale'] ?? null) : null;
    }

    /**
     * Selects a profile the caller has already been authorized for.
     */
    public function activate(Profile $profile): void
    {
        $this->context()->renew();
        $this->store($profile);

        // An app keeps its own selection; the cookie is a browser's.
        if ($this->context()->device() !== null) {
            return;
        }

        if ($profile->hasPin()) {
            $this->remember('', 1);
        } else {
            $this->remember((string) $profile->id, $this->config->rememberProfileSeconds);
        }
    }

    /**
     * Keeps the session unlocked after the visitor changed the active profile.
     */
    public function refresh(Profile $profile): void
    {
        $state = $this->context()->get(self::SESSION_KEY);

        if (is_array($state) && $state['profile_id'] === $profile->id) {
            $this->activate($profile);
        }
    }

    /**
     * Selects the profile this browser remembers, if it is the account's and has no PIN.
     * An app's request has no such cookie to trust.
     */
    public function restoreRemembered(User $account): ?Profile
    {
        if ($this->context()->device() !== null) {
            return null;
        }

        $id = service('request')->getCookie(self::COOKIE);

        if (! is_string($id) || ! ctype_digit($id)) {
            return null;
        }

        try {
            $profile = $this->profiles->get($account, (int) $id);
        } catch (IdentityException) {
            return null;
        }

        if ($profile->hasPin()) {
            return null;
        }

        $this->activate($profile);

        return $profile;
    }

    public function clear(): void
    {
        $this->context()->remove(self::SESSION_KEY);
    }

    /**
     * The cookie only names a profile without a PIN, and ownership is checked when
     * it is read. It is Secure on HTTPS; the framework refuses to send a Secure
     * cookie over the plain HTTP of the local development stack.
     */
    private function remember(string $value, int $seconds): void
    {
        service('response')->setCookie(
            self::COOKIE,
            $value,
            $seconds,
            secure: service('request')->isSecure(),
        );
    }

    private function store(Profile $profile): void
    {
        $this->context()->set([self::SESSION_KEY => [
            'user_id'    => $profile->userId,
            'profile_id' => $profile->id,
            'locale'     => $profile->locale,
            'pin_mark'   => $this->pinMark($profile),
            'seen_at'    => Time::now()->getTimestamp(),
        ]]);
    }

    /** Reached at call time: the context belongs to the request, not to this service. */
    private function context(): ClientContext
    {
        return service('clientContext');
    }

    private function pinMark(Profile $profile): string
    {
        return $profile->pinHash === null ? '' : hash('sha256', $profile->pinHash);
    }
}
