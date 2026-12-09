<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use CodeIgniter\Settings\Settings;
use Modules\Metadata\Config\Metadata;
use Throwable;

/**
 * The TMDB token an administrator typed on the setup page, kept encrypted in the settings table.
 * A token in .env takes precedence (Metadata::token()).
 */
final class TmdbTokenStore
{
    private const KEY = Metadata::class . '.tmdbTokenSealed';

    /** The saved token, or an empty string. Read from the database each time, so workers see a new one. */
    public static function read(): string
    {
        try {
            $sealed = (string) (new Settings(config('Settings')))->get(self::KEY);

            return $sealed === '' ? '' : (string) service('encrypter')->decrypt((string) base64_decode($sealed, true));
        } catch (Throwable $e) {
            // No database yet, or another encryption key than the one that sealed it.
            log_message('warning', 'The saved TMDB token cannot be read: ' . $e::class);

            return '';
        }
    }

    /** @throws Throwable without an encryption key */
    public static function save(string $token): void
    {
        service('settings')->set(self::KEY, base64_encode((string) service('encrypter')->encrypt($token)));
    }

    public static function forget(): void
    {
        service('settings')->forget(self::KEY);
    }
}
