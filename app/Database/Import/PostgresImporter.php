<?php

declare(strict_types=1);

namespace App\Database\Import;

use CodeIgniter\Database\BaseConnection;
use RuntimeException;

/**
 * Copies a PostgreSQL database into a freshly migrated SQLite database (ADR-18, T10.8). It is
 * the only code that still needs PostgreSQL once the application runs on SQLite, and it is used
 * once per installation.
 *
 * The source is only read, inside one read-only transaction, so a running application sees
 * nothing and the copy is one consistent snapshot. Sign-ins and playback grants are left out:
 * nobody should come back signed in or keep a grant from a database that was copied.
 */
final class PostgresImporter
{
    /** Migrations written after the PostgreSQL schema was frozen; they exist only on SQLite. */
    private const LATER_MIGRATIONS = ['2026-12-09-130000', '2026-12-14-100000', '2026-12-15-100000', '2026-12-16-000001', '2026-12-16-100000', '2026-12-17-000001', '2026-12-17-000002', '2026-12-18-000001', '2026-12-18-000002', '2026-12-19-000001', '2026-12-20-000001', '2026-12-20-000002', '2026-12-20-000003', '2026-12-20-000004'];

    /** Tables created by those migrations: PostgreSQL has none of them, so they start empty. */
    private const LATER_TABLES = [
        'devices', 'device_pairings', 'account_access', 'invitations', 'invitation_redemptions', 'access_grants',
        'login_challenges', 'web_sessions', 'refresh_tokens', 'native_authorizations', 'title_requests', 'expected_shows', 'expected_episodes',
        'media_file_checks', 'audio_fingerprints', 'media_markers', 'watch_parties', 'watch_party_members',
    ];

    /** Tables of the removed external sources module: they stay behind in PostgreSQL, with their migrations. */
    private const REMOVED_TABLES = [
        'series_follows', 'tracked_episodes', 'tracked_series', 'download_tasks', 'source_scan_runs',
        'ai_requests', 'page_samples', 'extraction_rule_sets', 'external_items', 'external_sources',
        'ai_providers', 'source_hosts',
    ];

    /** Columns dropped from a table by a later migration (profile PINs went with the one-identity change); their values are not copied. */
    private const REMOVED_COLUMNS = [
        'profiles' => ['pin_hash', 'pin_failed_attempts', 'pin_lockouts', 'pin_locked_until'],
    ];

    /** Tables whose rows are not copied (the migrations are compared instead). */
    public const SKIPPED = ['ci_sessions', 'playback_sessions', 'migrations'];

    /** Rows read from PostgreSQL at a time. */
    private const CHUNK = 1000;

    /**
     * @return list<ImportedTable> one entry per table of the SQLite database
     *
     * @throws RuntimeException when the two schemas differ or a copy does not match its source
     */
    public function run(BaseConnection $postgres, BaseConnection $sqlite): array
    {
        $tables = $this->targetTables($sqlite);
        $this->checkSchemas($postgres, $sqlite, $tables);

        $report = [];
        $sqlite->query('PRAGMA foreign_keys = OFF');

        try {
            $postgres->query('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');

            try {
                foreach ($tables as $table) {
                    $report[] = in_array($table, [...self::SKIPPED, ...self::LATER_TABLES], true)
                        ? new ImportedTable($table, 0, 0, true)
                        : $this->copy($postgres, $sqlite, $table);
                }
            } finally {
                $postgres->query('ROLLBACK');
            }
        } finally {
            $sqlite->query('PRAGMA foreign_keys = ON');
        }

        $this->checkIntegrity($sqlite);

        return $report;
    }

    /** @return list<string> */
    private function targetTables(BaseConnection $sqlite): array
    {
        $rows = $sqlite->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY name",
        )->getResultArray();

        return array_map(static fn (array $row): string => (string) $row['name'], $rows);
    }

    /**
     * Nothing may be lost silently: every PostgreSQL table and column must have a place.
     *
     * @param list<string> $tables
     */
    private function checkSchemas(BaseConnection $postgres, BaseConnection $sqlite, array $tables): void
    {
        $source = [];

        foreach (
            $postgres->query(
                "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public' ORDER BY table_name, ordinal_position",
            )->getResultArray() as $row
        ) {
            $source[$row['table_name']][] = $row['column_name'];
        }

        $this->checkMigrations($postgres, $sqlite);
        $missing = array_diff(array_keys($source), $tables, self::REMOVED_TABLES);

        if ($missing !== []) {
            throw new RuntimeException('PostgreSQL has tables the SQLite database does not: ' . implode(', ', $missing));
        }

        foreach (array_diff($tables, self::LATER_TABLES) as $table) {
            if (! isset($source[$table])) {
                throw new RuntimeException("PostgreSQL has no table {$table}; is it fully migrated?");
            }

            $lost = array_diff($source[$table], $this->columns($sqlite, $table), self::REMOVED_COLUMNS[$table] ?? []);

            if ($lost !== []) {
                throw new RuntimeException("PostgreSQL has columns the SQLite table {$table} does not: " . implode(', ', $lost));
            }
        }
    }

    /** The schemas can only agree when the same migrations ran on both. */
    private function checkMigrations(BaseConnection $postgres, BaseConnection $sqlite): void
    {
        $list = static fn (BaseConnection $db): array => array_map(
            static fn (array $row): string => $row['namespace'] . ' ' . $row['version'],
            $db->query('SELECT namespace, version FROM migrations ORDER BY namespace, version')->getResultArray(),
        );
        $source = array_values(array_filter($list($postgres), static fn (string $entry): bool => ! str_starts_with($entry, 'Modules\Sources ')));
        $target = $list($sqlite);

        // The PostgreSQL schema was frozen at T10.9. Later migrations only change SQLite, and the
        // column check below still catches anything that would be lost. Any other difference
        // means PostgreSQL is out of date.
        $later = array_values(array_filter($target, static fn (string $entry): bool => in_array(substr($entry, (int) strrpos($entry, ' ') + 1), self::LATER_MIGRATIONS, true)));

        if ($source !== array_values(array_diff($target, $later))) {
            throw new RuntimeException(
                'The migrations differ. Only in PostgreSQL: ' . (implode(', ', array_diff($source, $target)) ?: 'none')
                . '. Only in SQLite: ' . (implode(', ', array_diff($target, $source, $later)) ?: 'none') . '.',
            );
        }
    }

    /** @return list<string> */
    private function columns(BaseConnection $sqlite, string $table): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['name'],
            $sqlite->query('PRAGMA table_info(' . $sqlite->escapeIdentifiers($table) . ')')->getResultArray(),
        );
    }

    private function copy(BaseConnection $postgres, BaseConnection $sqlite, string $table): ImportedTable
    {
        $columns = [];

        foreach (
            $postgres->query(
                "SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? ORDER BY ordinal_position",
                [$table],
            )->getResultArray() as $row
        ) {
            $columns[(string) $row['column_name']] = (string) $row['data_type'];
        }

        $names  = array_keys($columns);
        $select = implode(', ', array_map(fn (string $name): string => $this->expression($table, $name, $columns[$name]) . ' AS ' . $this->quote($name), $names));
        $insert = 'INSERT INTO ' . $this->quote($table) . ' (' . implode(', ', array_map($this->quote(...), $names))
            . ') VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')';

        $copied = 0;
        $postgres->query('DECLARE pms_import CURSOR FOR SELECT ' . $select . ' FROM ' . $this->quote($table));
        $sqlite->transStart();

        try {
            do {
                $rows = $postgres->query('FETCH FORWARD ' . self::CHUNK . ' FROM pms_import')->getResultArray();

                foreach ($rows as $row) {
                    $sqlite->query($insert, array_values($row));
                    $copied++;
                }
            } while (count($rows) === self::CHUNK);

            $sqlite->transComplete();
        } catch (\Throwable $e) {
            $sqlite->transRollback();

            throw $e;
        } finally {
            $postgres->query('CLOSE pms_import');
        }

        $expected = (int) $postgres->query('SELECT count(*) AS total FROM ' . $this->quote($table))->getRow()->total;
        $actual   = (int) $sqlite->query('SELECT count(*) AS total FROM ' . $this->quote($table))->getRow()->total;

        if ($copied !== $expected || $actual !== $expected) {
            throw new RuntimeException("Table {$table}: PostgreSQL has {$expected} rows, {$actual} arrived in SQLite.");
        }

        return new ImportedTable($table, $expected, $actual, false);
    }

    /** The PostgreSQL expression that gives a column the way SQLite stores it. */
    private function expression(string $table, string $column, string $type): string
    {
        $name = $this->quote($column);

        return match ($type) {
            'boolean'                     => "CASE WHEN {$name} THEN 1 WHEN NOT {$name} THEN 0 END",
            'timestamp with time zone'    => "to_char({$name} AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')",
            'timestamp without time zone' => "to_char({$name}, 'YYYY-MM-DD HH24:MI:SS')",
            'date'                        => "to_char({$name}, 'YYYY-MM-DD')",
            'inet'                        => "host({$name})",
            'json', 'jsonb', 'uuid'       => "{$name}::text",
            'bytea'                       => throw new RuntimeException("Column {$table}.{$column} is binary; the importer does not know where it goes."),
            default                       => $name,
        };
    }

    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private function checkIntegrity(BaseConnection $sqlite): void
    {
        $problems = $sqlite->query('PRAGMA foreign_key_check')->getResultArray();

        if ($problems !== []) {
            $first = $problems[0];

            throw new RuntimeException(sprintf(
                'The copy breaks a foreign key (%d rows, first: table %s row %s refers to %s).',
                count($problems),
                (string) $first['table'],
                (string) $first['rowid'],
                (string) $first['parent'],
            ));
        }

        $check = (string) $sqlite->query('PRAGMA integrity_check')->getRow()->integrity_check;

        if ($check !== 'ok') {
            throw new RuntimeException('The SQLite integrity check failed: ' . $check);
        }
    }
}
