<?php

declare(strict_types=1);

namespace Modules\Library\Support;

/**
 * Reads an open_basedir value without applying it, to explain why PHP cannot
 * see a path. PHP itself decides what is allowed; this only names the cause,
 * and judges settings of another PHP (a .user.ini) than the running one.
 */
final class OpenBasedir
{
    /** The restriction of the running PHP; empty when there is none. */
    public static function current(): string
    {
        return (string) ini_get('open_basedir');
    }

    /**
     * Whether a path lies in one of the listed directories. Compares the paths
     * as written: symbolic links are not followed.
     *
     * @param string $setting entries separated as in php.ini; empty allows everything
     * @param string $path    absolute
     */
    public static function allows(string $setting, string $path): bool
    {
        if (trim($setting) === '') {
            return true;
        }

        $path = rtrim($path, '/') . '/';

        foreach (explode(PATH_SEPARATOR, $setting) as $entry) {
            // A relative entry such as "." depends on the request and cannot be judged.
            if (str_starts_with($entry, '/') && str_starts_with($path, rtrim($entry, '/') . '/')) {
                return true;
            }
        }

        return false;
    }
}
