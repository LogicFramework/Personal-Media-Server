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
     * on a unique key. The statement is refused instead. Read the id with insertID(), or select
     * inside "BEGIN IMMEDIATE" (one writer at a time) and update afterwards.
     *
     * @return bool|SQLite3Result
     */
    protected function execute(string $sql)
    {
        if (preg_match('/^\s*(WITH\s.+\s)?(INSERT|UPDATE|DELETE|REPLACE)\s.*\sRETURNING\s/is', $sql) === 1) {
            throw new DatabaseException('RETURNING cannot be used with the SQLite3 extension: it runs the statement twice.');
        }

        return parent::execute($sql);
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
