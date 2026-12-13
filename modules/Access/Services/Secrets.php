<?php

declare(strict_types=1);

namespace Modules\Access\Services;

use RuntimeException;

/**
 * Keyed verifiers and random tokens. Codes and tokens are stored only as an HMAC under a key
 * derived from the installation key (`encryption.key`), so a copy of the database alone does not
 * allow guessing a six-digit code offline.
 */
final class Secrets
{
    public static function hmac(string $purpose, string $value): string
    {
        return hash_hmac('sha256', $value, self::key($purpose));
    }

    /** A random URL-safe token of $bytes bytes of entropy. */
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function equals(string $a, string $b): bool
    {
        return hash_equals($a, $b);
    }

    private static function key(string $purpose): string
    {
        $key = (string) config('Encryption')->key;

        if ($key === '') {
            throw new RuntimeException('The installation has no encryption key.');
        }

        return hash_hkdf('sha256', $key, 32, 'pms.access.' . $purpose);
    }
}
