<?php

declare(strict_types=1);

namespace App\Support;

/**
 * What the public demo refuses: every method that may change something, except
 * signing in and out (also of a phone app), playing and connecting a television, and the few GETs
 * that list the disk, call an outside service or describe the host and other
 * visitors. A new route is therefore refused until it is listed here.
 */
final class DemoRules
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** Unsafe requests that are let through, as "METHOD path". */
    private const ALLOWED = [
        '#^POST login/password\z#',
        '#^POST logout\z#',
        '#^POST api/v1/playback\z#',
        '#^POST api/v1/playback/[^/]+/seek\z#',
        '#^DELETE api/v1/playback/[^/]+\z#',
        '#^POST stream/[^/]+/progress\z#',
        // A phone app signs in with the published password and renews what it got.
        '#^POST api/v1/auth/password\z#',
        '#^POST api/v1/auth/refresh\z#',
        // A television asks for a code, a visitor approves it, the television collects its token.
        '#^POST api/v1/devices/pair\z#',
        '#^POST api/v1/devices/pair/token\z#',
        '#^POST pair\z#',
        // Signing out, and removing a device: DeviceController lets a device remove only itself.
        '#^POST api/v1/auth/logout\z#',
        '#^DELETE api/v1/devices/[0-9]{1,18}\z#',
    ];

    /** Paths that are refused even to read. */
    private const REFUSED_READS = [
        '#^api/v1/admin/titles/[^/]+/search\z#',
        '#^libraries/new\z#',
        '#^libraries/[^/]+/folders/new\z#',
        '#^api/v1/libraries/browse\z#',
        '#^admin/(server|health|storage|streams|jobs|jobs/status)\z#',
        '#^admin/import/[^/]+/not-found\z#',
        '#^admin/playback-check/[^/]+\z#',
        '#^api/v1/(sessions|devices)\z#',
        // Watch parties and remote control would show one visitor what another plays.
        '#^(remote|party/[^/]+)\z#',
        '#^api/v1/admin/(jobs|scans|activity|health|playback-sessions|overview)\z#',
    ];

    /** Searches TMDB live, but only when it is given something to look for. */
    private const SEARCH_PAGE = '#^admin/titles/[^/]+/match\z#';

    /** @param array<array-key, mixed> $query */
    public static function refuses(string $method, string $path, array $query = []): bool
    {
        $method = strtoupper($method);
        $path   = self::normalize($path);

        // No address has one, and a line break would slip past patterns that end at the end.
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return true;
        }

        if (! in_array($method, self::SAFE_METHODS, true)) {
            return ! self::matches(self::ALLOWED, $method . ' ' . $path);
        }

        if ($method === 'OPTIONS') {
            return false;
        }

        if (preg_match(self::SEARCH_PAGE, $path) === 1) {
            return ($query['q'] ?? '') !== '';
        }

        return self::matches(self::REFUSED_READS, $path);
    }

    /** The path as the router reads it (decoded, without outer spaces and slashes), in lower case. */
    private static function normalize(string $path): string
    {
        $path = strtolower(trim(urldecode($path), '/ '));

        return preg_replace('#^index\.php(/+|\z)#', '', $path) ?? $path;
    }

    /** @param list<string> $patterns */
    private static function matches(array $patterns, string $subject): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $subject) === 1) {
                return true;
            }
        }

        return false;
    }
}
