<?php

declare(strict_types=1);

namespace Tests\database;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\MigrationRunner;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use Config\Migrations;

/**
 * ADR-18: the whole schema builds on SQLite from an empty file (T10.2).
 *
 * @internal
 */
final class SqliteSchemaTest extends CIUnitTestCase
{
    private string $file = '';

    private BaseConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms-schema-' . bin2hex(random_bytes(6)) . '.db';
        $this->conn   = Database::connect([
            'DBDriver'    => 'App\Database\Sqlite',
            'database'    => $this->file,
            'DBPrefix'    => '',
            'foreignKeys' => true,
        ], false);
    }

    protected function tearDown(): void
    {
        $this->conn->close();

        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testEveryMigrationRunsOnAnEmptyFile(): void
    {
        $this->runner()->setNamespace(null)->latest();

        $tables = $this->tables();

        foreach (
            ['jobs', 'libraries', 'media_files', 'titles', 'playback_progress', 'playback_sessions',
            'ci_sessions', 'collections', 'users'] as $table
        ) {
            $this->assertContains($table, $tables, $table);
        }

        // The external sources module was removed; its tables are dropped.
        $this->assertNotContains('external_sources', $tables);
        $this->assertNotContains('ai_providers', $tables);

        $this->assertSame([], $this->conn->query('PRAGMA foreign_key_check')->getResultArray());
        $this->assertSame('ok', $this->conn->query('PRAGMA integrity_check')->getRow()->integrity_check);
    }

    public function testChecksAndDefaultsAreKept(): void
    {
        $this->runner()->setNamespace(null)->latest();

        $this->conn->query("INSERT INTO jobs (type) VALUES ('scan')");
        $job = $this->conn->query('SELECT * FROM jobs')->getRowArray();

        $this->assertSame('default', $job['queue']);
        $this->assertSame('queued', $job['status']);
        $this->assertSame('{}', $job['payload']);
        $this->assertNotNull($job['created_at']);

        $this->expectException(\Throwable::class);
        $this->conn->query("INSERT INTO jobs (type, status) VALUES ('scan', 'nonsense')");
    }

    public function testTheActiveJobKeyStaysUnique(): void
    {
        $this->runner()->setNamespace(null)->latest();

        $this->conn->query("INSERT INTO jobs (type, dedupe_key) VALUES ('scan', 'k')");

        $this->expectException(\Throwable::class);
        $this->conn->query("INSERT INTO jobs (type, dedupe_key) VALUES ('scan', 'k')");
    }

    public function testEverythingRollsBackToAnEmptyDatabase(): void
    {
        $runner = $this->runner();
        $runner->setNamespace(null)->latest();
        $runner->setNamespace(null)->regress(0);

        $left = array_diff($this->tables(), ['migrations']);

        $this->assertSame([], array_values($left));
    }

    /**
     * pms-backup.sh removes these rows from its copy; what depends on them has to go with them,
     * or the copy keeps orphans and its own check refuses it.
     */
    public function testWhatDependsOnTheRowsABackupRemovesGoesWithThem(): void
    {
        $this->runner()->setNamespace(null)->latest();

        $removed = ['ci_sessions', 'playback_sessions', 'devices', 'device_pairings', 'auth_identities'];

        foreach ($this->tables() as $table) {
            foreach ($this->conn->query('PRAGMA foreign_key_list("' . $table . '")')->getResultArray() as $key) {
                if (in_array($key['table'], $removed, true)) {
                    $this->assertContains($key['on_delete'], ['CASCADE', 'SET NULL'], "{$table}.{$key['from']} -> {$key['table']}");
                }
            }
        }
    }

    private function runner(): MigrationRunner
    {
        $config          = new Migrations();
        $config->enabled = true;

        return new MigrationRunner($config, $this->conn);
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        $rows = $this->conn->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->getResultArray();

        return array_column($rows, 'name');
    }
}
