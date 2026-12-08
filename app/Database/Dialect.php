<?php

declare(strict_types=1);

namespace App\Database;

use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

/**
 * The SQL fragments of the SQLite database (ADR-18) that are easier to read by name than to
 * repeat: the clock, intervals, folding, typo search. Times are UTC text, `YYYY-MM-DD HH:MM:SS`.
 */
final class Dialect
{
    public static function of(BaseConnection $db): self
    {
        return new self();
    }

    /**
     * Lower case and without accents, as the search compares names.
     */
    public function fold(string $expression): string
    {
        return "pms_fold({$expression})";
    }

    /**
     * `$left LIKE $right`, with a backslash as the escape character.
     */
    public function like(string $left, string $right): string
    {
        return "{$left} LIKE {$right} ESCAPE '\\'";
    }

    /**
     * True when the text of `$needle` (folded here) is close to a stretch of `$haystack`
     * (already folded): the PHP twin of pg_trgm's `<%` with the threshold.
     */
    public function typo(string $needle, string $haystack, string $threshold): string
    {
        return "pms_word_similar({$this->fold($needle)}, {$haystack}, {$threshold}) = 1";
    }

    /**
     * How close the text is, 0 to 1 (both folded by the caller).
     */
    public function closeness(string $needle, string $haystack): string
    {
        return "pms_word_similarity({$needle}, {$haystack})";
    }

    /**
     * The largest of several values.
     *
     * @param list<string> $expressions
     */
    public function greatest(array $expressions): string
    {
        $list = implode(', ', $expressions);

        // SQLite's max() with two or more arguments is the scalar one.
        return count($expressions) === 1 ? $list : "max({$list})";
    }

    /**
     * The start of the current UTC month or day.
     */
    public function startOf(string $unit): string
    {
        return "datetime('now', 'start of {$unit}')";
    }

    /**
     * The database clock.
     */
    public function now(): string
    {
        return "strftime('%Y-%m-%d %H:%M:%S', 'now')";
    }

    /**
     * The clock plus a bound number of seconds.
     */
    public function nowPlusSeconds(): string
    {
        return "datetime('now', '+' || ? || ' seconds')";
    }

    /**
     * The clock minus a bound number of $unit (seconds, minutes, hours or days).
     */
    public function nowMinus(string $unit): string
    {
        if (! in_array($unit, ['seconds', 'minutes', 'hours', 'days'], true)) {
            throw new InvalidArgumentException('Unknown time unit.');
        }

        return "datetime('now', '-' || ? || ' {$unit}')";
    }

    /**
     * The clock minus the number of minutes held by a column.
     */
    public function nowMinusMinutesOf(string $column): string
    {
        return "datetime('now', '-' || {$column} || ' minutes')";
    }

    /**
     * True when the column's minute is later than the minute a bound number of minutes ago:
     * whole minutes are compared.
     */
    public function withinMinutes(string $column): string
    {
        return "strftime('%Y-%m-%d %H:%M', {$column}) > strftime('%Y-%m-%d %H:%M', 'now', '-' || ? || ' minutes')";
    }

    /**
     * The year of a date or timestamp column, as a number.
     */
    public function yearOf(string $column): string
    {
        return "CAST(strftime('%Y', {$column}) AS INTEGER)";
    }

    /**
     * Seconds since 1970 of a timestamp column.
     */
    public function epoch(string $column): string
    {
        return "CAST(strftime('%s', {$column}) AS INTEGER)";
    }
}
