<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use CodeIgniter\Settings\Settings;
use Throwable;

/**
 * A secret kept encrypted in the settings table (same scheme as the TMDB token). It is never
 * returned to a page: the forms only show whether one is set.
 */
final class SealedSetting
{
    public static function has(string $key): bool
    {
        return self::read($key) !== '';
    }

    public static function read(string $key): string
    {
        try {
            $sealed = (string) (new Settings(config('Settings')))->get($key);

            return $sealed === '' ? '' : (string) service('encrypter')->decrypt((string) base64_decode($sealed, true));
        } catch (Throwable $e) {
            log_message('warning', 'A sealed setting cannot be read: ' . $e::class);

            return '';
        }
    }

    /** @throws Throwable without an encryption key */
    public static function save(string $key, string $secret): void
    {
        service('settings')->set($key, base64_encode((string) service('encrypter')->encrypt($secret)));
    }

    public static function forget(string $key): void
    {
        service('settings')->forget($key);
    }
}
