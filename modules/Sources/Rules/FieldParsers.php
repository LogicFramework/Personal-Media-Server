<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The built-in `parse` operations. Each takes text and gives a value or null; none
 * can do more than read a number, a date or an address from it.
 */
final class FieldParsers
{
    public static function season(string $text): ?int
    {
        return self::number($text, ['/\bS(\d{1,3})\s*E\d{1,4}\b/i', '/\bseason\s*(\d{1,3})\b/i', '/\b(\d{1,3})x\d{1,4}\b/i', '/^\s*(\d{1,3})\s*$/']);
    }

    public static function episode(string $text): ?int
    {
        return self::number($text, ['/\bS\d{1,3}\s*E(\d{1,4})\b/i', '/\bepisode\s*(\d{1,4})\b/i', '/\bep\.?\s*(\d{1,4})\b/i', '/\b\d{1,3}x(\d{1,4})\b/i', '/^\s*(\d{1,4})\s*$/']);
    }

    public static function year(string $text): ?int
    {
        return preg_match('/\b(19\d{2}|20\d{2})\b/', $text, $m) === 1 ? (int) $m[1] : null;
    }

    /** ISO 8601 only: `2026-12-08`, `2026-12-08T10:00:00Z`, with or without an offset. */
    public static function dateIso(string $text): ?DateTimeImmutable
    {
        $text = trim($text);

        if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $text) !== 1) {
            return null;
        }

        try {
            return (new DateTimeImmutable($text, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    public static function dateFormat(string $text, string $format): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!' . $format, trim($text), new DateTimeZone('UTC'));
        $err  = DateTimeImmutable::getLastErrors();

        return $date !== false && ($err === false || ($err['warning_count'] === 0 && $err['error_count'] === 0)) ? $date : null;
    }

    /** An absolute http(s) address, resolved against the page it was found on; anything else is nothing. */
    public static function url(string $text, string $pageUrl): ?string
    {
        $text = trim($text);

        if ($text === '' || strlen($text) > 2048 || preg_match('/[\x00-\x20]/', $text) === 1) {
            return null;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $text) === 1) {
            return preg_match('#^https?://#i', $text) === 1 ? $text : null;
        }

        $parts = parse_url($pageUrl);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $root = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return match (true) {
            str_starts_with($text, '//') => $parts['scheme'] . ':' . $text,
            str_starts_with($text, '/')  => $root . $text,
            str_starts_with($text, '#')  => null,
            str_starts_with($text, '?')  => $root . ($parts['path'] ?? '/') . $text,
            default                      => $root . rtrim(str_replace('\\', '/', dirname($parts['path'] ?? '/')), '/') . '/' . $text,
        };
    }

    /**
     * @param list<string> $patterns
     */
    private static function number(string $text, array $patterns): ?int
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }
}
