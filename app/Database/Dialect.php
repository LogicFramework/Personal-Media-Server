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
     * Seconds since 1970 of a timestamp column.
     */
    public function epoch(string $column): string
    {
        return $this->sqlite
            ? "CAST(strftime('%s', {$column}) AS INTEGER)"
            : "floor(extract(epoch FROM {$column}))::bigint";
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
