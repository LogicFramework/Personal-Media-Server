<?php

declare(strict_types=1);

namespace App\Database;

use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;

/**
 * The few SQL fragments that differ between SQLite (the target, ADR-18) and PostgreSQL
 * (kept until T10.9). Times are UTC text on SQLite, `YYYY-MM-DD HH:MM:SS`.
 */
final class Dialect
{
    public function __construct(private readonly bool $sqlite)
    {
    }

    public static function of(BaseConnection $db): self
    {
        return new self(SqliteBaseline::isSqlite($db));
    }

    public function isSqlite(): bool
    {
        return $this->sqlite;
    }

    /**
     * Lower case and without accents, as the search compares names.
     */
    public function fold(string $expression): string
    {
        return $this->sqlite ? "pms_fold({$expression})" : "public.pms_fold({$expression})";
    }

    /**
     * `$left LIKE $right`, with a backslash as the escape character on both databases.
     */
    public function like(string $left, string $right): string
    {
        return $this->sqlite ? "{$left} LIKE {$right} ESCAPE '\'" : "{$left} LIKE {$right}";
    }

    /**
     * True when the text of `$needle` (folded here) is close to a stretch of `$haystack`
     * (already folded): pg_trgm's `<%` with the threshold, or its PHP twin.
     */
    public function typo(string $needle, string $haystack, string $threshold): string
    {
        return $this->sqlite
            ? "pms_word_similar({$this->fold($needle)}, {$haystack}, {$threshold}) = 1"
            : "{$this->fold($needle)} OPERATOR(public.<%) {$haystack}";
    }

    /**
     * How close the text is, 0 to 1 (both folded by the caller).
     */
    public function closeness(string $needle, string $haystack): string
    {
        return $this->sqlite ? "pms_word_similarity({$needle}, {$haystack})" : "public.word_similarity({$needle}, {$haystack})";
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
        return $this->sqlite ? (count($expressions) === 1 ? $list : "max({$list})") : "GREATEST({$list})";
    }

    /**
     * The start of the current UTC month or day.
     */
    public function startOf(string $unit): string
    {
        return $this->sqlite
            ? "datetime('now', 'start of {$unit}')"
            : "date_trunc('{$unit}', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC'";
    }

    /**
     * Sets the typo threshold of the session where the database has one (pg_trgm).
     */
    public function typoThreshold(BaseConnection $db, string $threshold): void
    {
        if (! $this->sqlite) {
            $db->query("SELECT set_config('pg_trgm.word_similarity_threshold', ?, false)", [$threshold]);
        }
    }

    /**
     * The database clock.
     */
    public function now(): string
    {
        return $this->sqlite ? "strftime('%Y-%m-%d %H:%M:%S', 'now')" : 'now()';
    }

    /**
     * The clock plus a bound number of seconds.
     */
    public function nowPlusSeconds(): string
    {
        return $this->sqlite ? "datetime('now', '+' || ? || ' seconds')" : 'now() + make_interval(secs => ?)';
    }

    /**
     * The clock minus a bound number of $unit (seconds, minutes or days).
     */
    public function nowMinus(string $unit): string
    {
        $pg = match ($unit) {
            'seconds' => 'secs',
            'minutes' => 'mins',
            'days'    => 'days',
            default   => throw new InvalidArgumentException('Unknown time unit.'),
        };

        return $this->sqlite ? "datetime('now', '-' || ? || ' {$unit}')" : "now() - make_interval({$pg} => ?)";
    }

    /**
     * The clock minus the number of minutes held by a column.
     */
    public function nowMinusMinutesOf(string $column): string
    {
        return $this->sqlite ? "datetime('now', '-' || {$column} || ' minutes')" : "now() - make_interval(mins => {$column})";
    }

    /**
     * True when the column's minute is later than the minute a bound number of minutes ago:
     * whole minutes are compared.
     */
    public function withinMinutes(string $column): string
    {
        return $this->sqlite
            ? "strftime('%Y-%m-%d %H:%M', {$column}) > strftime('%Y-%m-%d %H:%M', 'now', '-' || ? || ' minutes')"
            : "date_trunc('minute', {$column}) > date_trunc('minute', now()) - make_interval(mins => ?)";
    }

    /**
     * The year of a date or timestamp column, as a number.
     */
    public function yearOf(string $column): string
    {
        return $this->sqlite ? "CAST(strftime('%Y', {$column}) AS INTEGER)" : "EXTRACT(YEAR FROM {$column})::int";
    }

    /**
     * Seconds since 1970 of a timestamp column.
     */
    public function epoch(string $column): string
    {
        return $this->sqlite
            ? "CAST(strftime('%s', {$column}) AS INTEGER)"
            : "floor(extract(epoch FROM {$column}))::bigint";
    }

    /**
     * Appended to a SELECT of rows that are changed next, inside a transaction. SQLite has no
     * row locks: its transactions begin immediate, so the rows cannot change in between.
     */
    public function rowLock(): string
    {
        return $this->sqlite ? '' : ' FOR UPDATE';
    }

    /**
     * Appended to a SELECT whose rows a worker is about to claim. SQLite has one writer at a
     * time (transactions begin immediate), PostgreSQL needs row locks that skip taken rows.
     */
    public function claimLock(): string
    {
        return $this->sqlite ? '' : ' FOR UPDATE SKIP LOCKED';
    }
}
