<?php

declare(strict_types=1);

namespace App\Database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\ConnectionInterface;

/**
 * Installs the SQLite schema of a module (ADR-18, T10.2).
 *
 * The PostgreSQL migrations stay as they are and keep running on PostgreSQL. On
 * SQLite the first migration of each module creates the module's final schema
 * from `Database/Sqlite/schema.sql`; its later migrations have nothing to do,
 * because the file already is their end state.
 */
final class SqliteBaseline
{
    public static function isSqlite(ConnectionInterface $db): bool
    {
        return $db instanceof BaseConnection
            && ($db->DBDriver === 'SQLite3' || str_ends_with($db->DBDriver, '\Sqlite'));
    }

    /**
     * Returns true when the migration is handled for SQLite (nothing else to run).
     */
    public static function up(ConnectionInterface $db, string $module, bool $baseline): bool
    {
        if (! self::isSqlite($db)) {
            return false;
        }

        if ($baseline) {
            foreach (self::statements($module) as $statement) {
                $db->query($statement);
            }
        }

        return true;
    }

    /**
     * Returns true when the migration is handled for SQLite (nothing else to run).
     */
    public static function down(ConnectionInterface $db, string $module, bool $baseline): bool
    {
        if (! self::isSqlite($db)) {
            return false;
        }

        if ($baseline) {
            $db->query('PRAGMA foreign_keys = OFF');

            foreach (array_reverse(self::tables($module)) as $table) {
                $db->query('DROP TABLE IF EXISTS "' . $table . '"');
            }

            $db->query('PRAGMA foreign_keys = ON');
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public static function tables(string $module): array
    {
        preg_match_all('/^CREATE TABLE (\w+) \(/m', self::read($module), $m);

        return $m[1];
    }

    /**
     * @return list<string>
     */
    private static function statements(string $module): array
    {
        $sql = preg_replace('/^--.*$/m', '', self::read($module)) ?? '';
        $out = [];

        foreach (explode(";\n", $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $out[] = $statement;
            }
        }

        return $out;
    }

    private static function read(string $module): string
    {
        $path = ROOTPATH . 'modules/' . $module . '/Database/Sqlite/schema.sql';
        $sql  = is_file($path) ? file_get_contents($path) : false;

        if ($sql === false) {
            throw new \RuntimeException('Missing SQLite schema of module ' . $module . '.');
        }

        return $sql;
    }
}
