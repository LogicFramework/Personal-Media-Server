<?php

declare(strict_types=1);

namespace Modules\Access\Services;

/**
 * This installation's own Google reCAPTCHA keys (v2 checkbox or v3 invisible). The secret is sealed and never shown again.
 * Nothing is global: a server without keys reports `captcha: null` and asks for no challenge, and
 * the administrator page says so plainly.
 */
final class CaptchaSettings
{
    private const SITE   = 'Access.captchaSiteKey';
    private const SECRET = 'Access.captchaSecretSealed';
    private const VERSION = 'Access.captchaVersion';

    public const V2 = 'v2';
    public const V3 = 'v3';

    /** Google's published keys that always pass, for development ("official test configuration"). */
    public const TEST_SITE_KEY = '6LeIxAcTAAAAAJcZVRqyHh71UMIEGNQ_MXjiZKhI';

    public function siteKey(): string
    {
        return (string) service('settings')->get(self::SITE);
    }

    /** v2 (a checkbox the person ticks) or v3 (invisible, scored). Keys of one version do not work for the other. */
    public function version(): string
    {
        return (string) service('settings')->get(self::VERSION) === self::V3 ? self::V3 : self::V2;
    }

    public function secret(): string
    {
        return SealedSetting::read(self::SECRET);
    }

    public function isEnabled(): bool
    {
        return $this->siteKey() !== '' && $this->secret() !== '';
    }

    public function hasSecret(): bool
    {
        return SealedSetting::has(self::SECRET);
    }

    /** @return array{provider: string, required: bool, site_key: string}|null */
    public function publicInfo(): ?array
    {
        return $this->isEnabled() ? ['provider' => 'recaptcha_' . $this->version(), 'required' => true, 'site_key' => $this->siteKey()] : null;
    }

    /** @throws AccessException */
    public function save(string $siteKey, string $secret, bool $remove = false, string $version = self::V2): void
    {
        if ($remove) {
            service('settings')->forget(self::SITE);
            service('settings')->forget(self::VERSION);
            SealedSetting::forget(self::SECRET);

            return;
        }

        $siteKey = trim($siteKey);

        if (preg_match('/\A[A-Za-z0-9_-]{20,100}\z/', $siteKey) !== 1) {
            throw AccessException::invalid(['site_key' => lang('Access.captcha.errKey')]);
        }

        if ($secret !== '' && preg_match('/\A[A-Za-z0-9_-]{20,100}\z/', $secret) !== 1) {
            throw AccessException::invalid(['secret' => lang('Access.captcha.errSecret')]);
        }

        if ($secret === '' && ! $this->hasSecret()) {
            throw AccessException::invalid(['secret' => lang('Access.captcha.errSecret')]);
        }

        service('settings')->set(self::SITE, $siteKey);
        service('settings')->set(self::VERSION, $version === self::V3 ? self::V3 : self::V2);

        if ($secret !== '') {
            SealedSetting::save(self::SECRET, $secret);
        }
    }

    /**
     * Whether keys can work for the address this server is reached at.
     *
     * @return array{kind: string, ok: bool}  kind: localhost, lan or public
     */
    public static function readiness(string $host): array
    {
        $host = strtolower($host);

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || $host === '127.0.0.1' || $host === '::1') {
            return ['kind' => 'localhost', 'ok' => true];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // reCAPTCHA domains are names: an address typed as a number cannot be registered.
            return ['kind' => 'lan', 'ok' => false];
        }

        if (! str_contains($host, '.') || str_ends_with($host, '.local') || str_ends_with($host, '.lan') || str_ends_with($host, '.home.arpa') || str_ends_with($host, '.internal')) {
            return ['kind' => 'lan', 'ok' => true];
        }

        return ['kind' => 'public', 'ok' => true];
    }
}
