<?php

declare(strict_types=1);

namespace Modules\Playback\Services\Cast;

use CodeIgniter\HTTP\ContentSecurityPolicy;
use Config\App;
use Config\Pms;
use Modules\Playback\Services\Decision\CastDevice;

/**
 * Google Cast (docs/STREAMING.md §9): whether the administrator switched it on,
 * whether a television could reach this server at all, and what the player page
 * has to allow for Google's sender.
 */
class CastSupport
{
    /** Properties of Config\Pms an administrator may change while the server runs. */
    public const SETTINGS = ['castEnabled', 'castDevice'];

    /** The server is not reached over HTTPS. */
    public const INSECURE = 'insecure';

    /** The address means "this computer": a television would ask itself. */
    public const LOCAL = 'local';

    /** An address or certificate that only the home network knows. */
    public const PRIVATE_NETWORK = 'private';

    /** The only remote script the application loads. */
    public const SDK_URL = 'https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1';

    /** The folders of gstatic.com that script loads further scripts from; not the whole host. */
    private const SCRIPT_SOURCES = [
        'https://www.gstatic.com/cv/js/sender/v1/',
        'https://www.gstatic.com/cast/sdk/libs/sender/',
        'https://www.gstatic.com/eureka/clank/',
    ];

    /**
     * The one <style> element the Cast button puts in its shadow tree. Should
     * Google change it, the button loses its colours but keeps working.
     */
    private const BUTTON_STYLE = 'sha256-UerH5kOUb7pSYWik1BdAKf1aCgpI0zlQzESn6K6C1AU=';

    /** Names no public certificate authority issues for. */
    private const PRIVATE_SUFFIXES = ['local', 'lan', 'home', 'internal', 'intranet', 'localdomain', 'home.arpa', 'test', 'invalid', 'example'];

    public function enabled(): bool
    {
        return (bool) service('settings')->get(Pms::class . '.castEnabled');
    }

    /** The device profile playback decisions are made for. */
    public function device(): CastDevice
    {
        return CastDevice::tryFrom((string) service('settings')->get(Pms::class . '.castDevice'))
            ?? CastDevice::ChromecastWithGoogleTv;
    }

    /** The address the television is given, ending in a slash. */
    public function baseUrl(): string
    {
        return rtrim(config(App::class)->baseURL, '/') . '/';
    }

    /** One of the constants above, or null when casting can work. */
    public function problem(): ?string
    {
        return self::problemOf($this->baseUrl(), config(Pms::class)->castPrivateCertificate);
    }

    public static function problemOf(string $baseUrl, bool $privateCertificate): ?string
    {
        $host = strtolower(trim((string) parse_url($baseUrl, PHP_URL_HOST), '[].'));

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1' || $host === '0.0.0.0' || str_starts_with($host, '127.')) {
            return self::LOCAL;
        }

        if ($host === '' || strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)) !== 'https') {
            return self::INSECURE;
        }

        if ($privateCertificate) {
            return self::PRIVATE_NETWORK;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                ? self::PRIVATE_NETWORK
                : null;
        }

        if (! str_contains($host, '.')) {
            return self::PRIVATE_NETWORK;
        }

        foreach (self::PRIVATE_SUFFIXES as $suffix) {
            if (str_ends_with($host, '.' . $suffix)) {
                return self::PRIVATE_NETWORK;
            }
        }

        return null;
    }

    /** Widens the policy of one page for Google's sender and its button. */
    public function allow(ContentSecurityPolicy $policy): void
    {
        foreach (self::SCRIPT_SOURCES as $source) {
            $policy->addScriptSrc($source);
        }

        $policy->addStyleSrc(self::BUTTON_STYLE);
    }
}
