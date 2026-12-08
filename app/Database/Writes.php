<?php

declare(strict_types=1);

namespace App\Database;

use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * UPDATE and DELETE that answer with the values of the rows they changed (ADR-18).
 *
 * PHP's SQLite3 extension cannot run RETURNING once, so on SQLite the matching rows are read
 * first and then changed, in one transaction (which begins immediate: nobody changes them in
 * between). PostgreSQL (until T10.9) uses RETURNING.
 */
final class Writes
{
    /**
     * `UPDATE $table SET $set WHERE $where`, answering with $column of every row changed.
     * Binds of the SET part come first, then those of the WHERE part. The WHERE must not
     * mention the table by an alias, and must not refer to columns the SET changes in a way
     * that makes it false afterwards (the rows are found before the change).
     *
     * @param list<mixed> $setBinds
     * @param list<mixed> $whereBinds
     *
     * @return list<mixed>
     */
    public static function update(BaseConnection $db, string $table, string $set, array $setBinds, string $where, array $whereBinds, string $column = 'id'): array
    {
        if (! SqliteBaseline::isSqlite($db)) {
            return self::values($db, "UPDATE {$table} SET {$set} WHERE {$where} RETURNING {$column}", [...$setBinds, ...$whereBinds], $column);
        }

        return self::inTransaction($db, static function () use ($db, $table, $set, $setBinds, $where, $whereBinds, $column): array {
            $found = self::values($db, "SELECT {$column} FROM {$table} WHERE {$where}", $whereBinds, $column);

            if ($found !== []) {
                $db->query("UPDATE {$table} SET {$set} WHERE {$where}", [...$setBinds, ...$whereBinds]);
            }

            return $found;
        });
    }

    /**
     * `DELETE FROM $table WHERE $where`, answering with $column of every row deleted.
     *
     * @param list<mixed> $binds
     *
     * @return list<mixed>
     */
    public static function delete(BaseConnection $db, string $table, string $where, array $binds, string $column = 'id'): array
    {
        if (! SqliteBaseline::isSqlite($db)) {
            return self::values($db, "DELETE FROM {$table} WHERE {$where} RETURNING {$column}", $binds, $column);
        }

        return self::inTransaction($db, static function () use ($db, $table, $where, $binds, $column): array {
            $found = self::values($db, "SELECT {$column} FROM {$table} WHERE {$where}", $binds, $column);

            if ($found !== []) {
                $db->query("DELETE FROM {$table} WHERE {$where}", $binds);
            }

            return $found;
        });
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<mixed>
     */
    private static function values(BaseConnection $db, string $sql, array $binds, string $column): array
    {
        $rows = $db->query($sql, $binds)->getResultArray();

        return array_column($rows, $column);
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private static function inTransaction(BaseConnection $db, callable $work): mixed
    {
        $db->transBegin();

        try {
            $result = $work();
            $db->transCommit();

            return $result;
        } catch (Throwable $e) {
            $db->transRollback();

            throw $e;
        }
    }
}
