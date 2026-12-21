<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Time-based one-time passwords (RFC 6238 over RFC 4226): HMAC-SHA-1, 6 digits, 30-second steps,
 * the parameters every authenticator app assumes when the otpauth link names nothing else.
 * Secrets travel as base32 (RFC 4648, no padding), as authenticator apps expect.
 */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** The step a moment belongs to. */
    public static function step(int $time): int
    {
        return intdiv($time, self::PERIOD);
    }

    /** The code of one step (RFC 4226 §5.3, dynamic truncation). */
    public static function code(#[SensitiveParameter] string $secret, int $step, int $digits = self::DIGITS, string $algorithm = 'sha1'): string
    {
        $hash   = hash_hmac($algorithm, pack('J', $step), $secret, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The step within $window steps of $time whose code is $code, preferring the latest; null when
     * none matches. Every candidate is compared, in constant time.
     */
    public static function match(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, int $time, int $window = 1): ?int
    {
        if (preg_match('/\A\d{' . self::DIGITS . '}\z/', $code) !== 1) {
            return null;
        }

        $now   = self::step($time);
        $found = null;

        for ($step = $now - $window; $step <= $now + $window; $step++) {
            if (hash_equals(self::code($secret, $step), $code)) {
                $found = $step;
            }
        }

        return $found;
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';

        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';

        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $bytes === '' ? '' : $out;
    }

    /** @throws InvalidArgumentException on characters outside the alphabet */
    public static function base32Decode(string $text): string
    {
        $text = strtoupper(rtrim(str_replace([' ', '-'], '', $text), '='));
        $bits = '';

        foreach (str_split($text) as $char) {
            $value = strpos(self::ALPHABET, $char);

            if ($value === false) {
                throw new InvalidArgumentException('Not base32.');
            }

            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }

        $out = '';

        foreach (str_split($bits, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr((int) bindec($chunk));
            }
        }

        return $text === '' ? '' : $out;
    }

    /**
     * The link an authenticator app reads (Key Uri Format): otpauth://totp/Issuer:account?…
     * Defaults are spelled out so that no app has to guess them.
     */
    public static function uri(string $issuer, string $account, #[SensitiveParameter] string $base32Secret): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);

        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret'    => $base32Secret,
            'issuer'    => $issuer,
            'algorithm' => 'SHA1',
            'digits'    => self::DIGITS,
            'period'    => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
