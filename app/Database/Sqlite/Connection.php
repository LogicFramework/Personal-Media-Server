<?php

declare(strict_types=1);

namespace App\Database\Sqlite;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Database\SQLite3\Connection as BaseConnection;
use SQLite3Result;

/**
 * The SQLite connection of the application (ADR-18). On top of the framework's driver it
 * switches on write-ahead logging, so readers never wait for the one writer, makes a waiting
 * writer retry instead of failing at once, and registers the functions the SQL relies on:
 * pms_fold(text) for accent-free comparison and REGEXP.
 */
class Connection extends BaseConnection
{
    /** Milliseconds a statement waits for another writer. */
    protected ?int $busyTimeout = 5000;

    /** NORMAL is safe with WAL: a power cut can lose the last commits, never corrupt the file. */
    protected ?int $synchronous = 1;

    protected $foreignKeys = true;

    public function initialize()
    {
        parent::initialize();

        if ($this->database !== ':memory:') {
            $this->connID->exec('PRAGMA journal_mode = WAL');
        }

        $this->connID->createFunction('pms_fold', Folding::fold(...), 1, SQLITE3_DETERMINISTIC);
        // The clock and epoch conversion under their PostgreSQL names, so that the same SQL runs on both.
        $this->connID->createFunction('now', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
        foreach (['days' => 86400, 'hours' => 3600, 'minutes' => 60, 'seconds' => 1] as $unit => $size) {
            $this->connID->createFunction(
                "{$unit}_ago",
                static fn (int|float|string|null $count): ?string => $count === null ? null : gmdate('Y-m-d H:i:s', time() - (int) ($count * $size)),
                1,
            );
        }

        $this->connID->createFunction('seconds_from_now', static fn (int|float|string|null $count): ?string => $count === null ? null : gmdate('Y-m-d H:i:s', time() + (int) $count), 1);
        $this->connID->createFunction('to_timestamp', static fn (int|float|string|null $epoch): ?string => $epoch === null ? null : gmdate('Y-m-d H:i:s', (int) $epoch), 1, SQLITE3_DETERMINISTIC);
        $this->connID->createFunction('jsonb_exists', static function (?string $json, ?string $key): int {
            $list = $json === null ? null : json_decode($json, true);

            return is_array($list) && $key !== null && in_array($key, $list, true) ? 1 : 0;
        }, 2, SQLITE3_DETERMINISTIC);
        $this->connID->createFunction('pms_word_similarity', WordSimilarity::of(...), 2, SQLITE3_DETERMINISTIC);
        $this->connID->createFunction('pms_word_similar', WordSimilarity::reaches(...), 3, SQLITE3_DETERMINISTIC);
        $this->connID->createFunction(
            'regexp',
            static fn (?string $pattern, ?string $value): int => $pattern !== null && $value !== null
                && @preg_match('/' . str_replace('/', '\/', $pattern) . '/u', $value) === 1 ? 1 : 0,
            2,
            SQLITE3_DETERMINISTIC,
        );
    }

    /**
     * PHP's SQLite3 extension runs "INSERT/UPDATE/DELETE ... RETURNING" a second time when the
     * result is read (checked on PHP 8.4 with SQLite 3.46): the row would be written twice, or fail
     * on a unique key. A single-row INSERT ... RETURNING is therefore run without the clause and
     * answered by selecting the new row; every other statement with RETURNING is refused. Read the
     * ids of an UPDATE or DELETE first, inside a transaction (one writer), then write.
     *
     * @return bool|SQLite3Result
     */
    protected function execute(string $sql)
    {
        // Bound values are already inside the text: a title whose description says "returning
        // home" must not look like the clause. Only what stands outside the quotes is read; the
        // masked copy has the same length, so positions found in it hold for the real statement.
        $shape = self::withoutLiterals($sql);

        if (preg_match('/^\s*(WITH\s.+\s)?(INSERT|UPDATE|DELETE|REPLACE)\s.*\sRETURNING\s/is', $shape) !== 1) {
            return parent::execute($sql);
        }

        $insert = '/^\s*INSERT\s+(?:OR\s+\w+\s+)?INTO\s+("?[\w.]+"?)\s(.*?)\sRETURNING\s+([^;]+?);?\s*$/is';

        if (preg_match($insert, $shape, $m) !== 1 || preg_match('/\bDO\s+UPDATE\b/i', $m[2]) === 1) {
            throw new DatabaseException('RETURNING cannot be used with the SQLite3 extension: it runs the statement twice.');
        }

        $done = parent::execute(substr($sql, 0, (int) strripos($shape, 'RETURNING')));

        if ($done === false || $this->connID->changes() === 0) {
            // Nothing was inserted (ON CONFLICT DO NOTHING): an empty answer.
            return parent::execute('SELECT ' . $m[3] . ' FROM ' . $m[1] . ' WHERE 0');
        }

        if ($this->connID->changes() > 1) {
            throw new DatabaseException('INSERT ... RETURNING of several rows is not supported on SQLite.');
        }

        return parent::execute('SELECT ' . $m[3] . ' FROM ' . $m[1] . ' WHERE rowid = ' . $this->connID->lastInsertRowID());
    }

    /** The statement with the inside of every 'text' replaced by x, same length. */
    private static function withoutLiterals(string $sql): string
    {
        return preg_replace_callback(
            "/'(?:[^']++|'')*+'/s",
            static fn (array $m): string => "'" . str_repeat('x', strlen($m[0]) - 2) . "'",
            $sql,
        ) ?? $sql;
    }

    /**
     * Every transaction starts as a write transaction. A deferred one that reads first and writes
     * later fails with "database is locked" at once when another writer committed in between, and
     * waiting does not help; an immediate one waits for its turn (busy_timeout) at the start. This
     * also replaces the advisory locks of PostgreSQL: code inside a transaction is exclusive.
     */
    // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
    protected function _transBegin(): bool
    {
        return $this->connID->exec('BEGIN IMMEDIATE');
    }
}
