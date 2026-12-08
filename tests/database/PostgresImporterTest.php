<?php

declare(strict_types=1);

namespace Tests\Database;

use App\Database\Import\PostgresImporter;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use RuntimeException;
use Throwable;

/**
 * The one-time copy of a PostgreSQL database into SQLite (T10.8), against a real PostgreSQL that
 * the test creates and drops. Skipped where no PostgreSQL server can be reached.
 *
 * @internal
 */
final class PostgresImporterTest extends CIUnitTestCase
{
    private const DATABASE = 'pms_import_test';

    /** @var array<string, mixed> */
    private array $settings = [];

    private ?BaseConnection $admin = null;

    private ?BaseConnection $postgres = null;

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();

        $host = (string) getenv('database_tests_hostname');

        if ($host === '' || ! extension_loaded('pgsql')) {
            $this->markTestSkipped('No PostgreSQL server is configured for the tests.');
        }

        $this->settings = [
            'DSN'      => '',
            'hostname' => $host,
            'username' => (string) getenv('database_tests_username'),
            'password' => (string) getenv('database_tests_password'),
            'DBDriver' => 'Postgre',
            'DBPrefix' => '',
            'port'     => (int) (getenv('database_tests_port') ?: 5432),
            'charset'  => 'utf8',
            'DBDebug'  => true,
        ];

        try {
            $this->admin = Database::connect($this->settings + ['database' => 'postgres'], false);
            $this->admin->initialize();
        } catch (Throwable) {
            $this->markTestSkipped('The PostgreSQL server cannot be reached.');
        }

        $this->admin->query('DROP DATABASE IF EXISTS ' . self::DATABASE);
        $this->admin->query('CREATE DATABASE ' . self::DATABASE);
        $this->file = sys_get_temp_dir() . '/pms-import-' . bin2hex(random_bytes(6)) . '.db';
        $this->spark('migrate', [
            'database_default_DBDriver' => 'Postgre',
            'database_default_database' => self::DATABASE,
            'database_default_hostname' => $this->settings['hostname'],
            'database_default_username' => $this->settings['username'],
            'database_default_password' => $this->settings['password'],
            'database_default_port'     => (string) $this->settings['port'],
        ]);
        $this->postgres = Database::connect($this->settings + ['database' => self::DATABASE], false);
        $this->postgres->query("SET TIME ZONE 'Europe/Bucharest'");
    }

    protected function tearDown(): void
    {
        $this->postgres?->close();

        if ($this->admin !== null) {
            $this->admin->query('DROP DATABASE IF EXISTS ' . self::DATABASE . ' WITH (FORCE)');
            $this->admin->close();
        }

        foreach ([$this->file, "{$this->file}-wal", "{$this->file}-shm"] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function testCopiesEveryTableWithTheTypesSqliteStores(): void
    {
        $pg = $this->postgres;
        $pg->query("INSERT INTO libraries (name, kind, enabled, shared_all, created_at) VALUES ('Films', 'movies', false, true, '2026-12-07 12:00:00+02')");
        $pg->query("INSERT INTO jobs (type, payload) VALUES ('scan', '{\"a\": [1, 2]}')");
        $pg->query("INSERT INTO audit_events (event, ip, context) VALUES ('login', '192.168.1.5', '{}'), ('logout', NULL, '{\"k\": \"v\"}')");
        $pg->query("INSERT INTO ci_sessions (id, ip_address, timestamp, data) VALUES ('s', '10.0.0.1', now(), '')");

        $sqlite = $this->sqlite();
        $report = (new PostgresImporter())->run($pg, $sqlite);

        $library = $sqlite->query('SELECT enabled, shared_all, created_at FROM libraries')->getRowArray();
        $this->assertSame(0, (int) $library['enabled']);
        $this->assertSame(1, (int) $library['shared_all']);
        // PostgreSQL's session time zone is Bucharest; SQLite keeps UTC.
        $this->assertSame('2026-12-07 10:00:00', $library['created_at']);
        $this->assertSame('{"a": [1, 2]}', $this->normalize((string) $sqlite->query('SELECT payload FROM jobs')->getRow()->payload));
        $events = $sqlite->query('SELECT event, ip, context FROM audit_events ORDER BY id')->getResultArray();
        $this->assertSame('192.168.1.5', $events[0]['ip']);
        $this->assertNull($events[1]['ip']);
        $this->assertSame(0, (int) $sqlite->query('SELECT count(*) AS n FROM ci_sessions')->getRow()->n);

        $lines = array_column(array_map(static fn ($t): array => ['t' => $t->table, 'l' => $t], $report), 'l', 't');
        $this->assertSame(1, $lines['libraries']->copied);
        $this->assertSame(2, $lines['audit_events']->copied);
        $this->assertTrue($lines['ci_sessions']->skipped);
    }

    public function testKeepsIdsSoReferencesStillPointAtTheirRows(): void
    {
        $pg = $this->postgres;
        $pg->query("INSERT INTO libraries (id, name, kind) OVERRIDING SYSTEM VALUE VALUES (7, 'Films', 'movies')");
        $pg->query("INSERT INTO library_folders (library_id, root_key, relative_path) VALUES (7, 'main', 'Movies')");

        $sqlite = $this->sqlite();
        (new PostgresImporter())->run($pg, $sqlite);

        $this->assertSame(7, (int) $sqlite->query('SELECT library_id FROM library_folders')->getRow()->library_id);
        $sqlite->query("INSERT INTO libraries (name, kind) VALUES ('Shows', 'shows')");
        $this->assertSame(8, (int) $sqlite->insertID());
    }

    public function testRefusesAnOutOfDateSchemaAndLeavesPostgresAlone(): void
    {
        $this->postgres->query("DELETE FROM migrations WHERE version = (SELECT max(version) FROM migrations)");
        $before = (int) $this->postgres->query('SELECT count(*) AS n FROM migrations')->getRow()->n;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('migrations differ');

        try {
            (new PostgresImporter())->run($this->postgres, $this->sqlite());
        } finally {
            $this->assertSame($before, (int) $this->postgres->query('SELECT count(*) AS n FROM migrations')->getRow()->n);
        }
    }

    private function sqlite(): BaseConnection
    {
        $this->spark('migrate', [
            'database_default_DBDriver' => 'App\Database\Sqlite',
            'database_default_database' => $this->file,
        ]);

        return Database::connect(['database' => $this->file] + config(Database::class)->sqlite, false);
    }

    private function normalize(string $json): string
    {
        return json_encode(json_decode($json, true), JSON_THROW_ON_ERROR) === '{"a":[1,2]}' ? '{"a": [1, 2]}' : $json;
    }

    /**
     * @param array<string, string> $environment
     */
    private function spark(string $command, array $environment): void
    {
        $process = proc_open(
            [PHP_BINARY, ROOTPATH . 'spark', $command, '--all', '--no-header'],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            ROOTPATH,
            array_merge(getenv(), ['CI_ENVIRONMENT' => 'development'], $environment),
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $this->assertSame(0, proc_close($process), $output);
    }
}
