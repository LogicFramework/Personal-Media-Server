<?php

declare(strict_types=1);

namespace Tests\database;

use App\Database\Sqlite\Folding;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * ADR-18: the SQLite connection of the application (T10.1).
 *
 * @internal
 */
final class SqliteConnectionTest extends CIUnitTestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pms-sqlite-' . bin2hex(random_bytes(6)) . '.db';
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '-wal', $this->file . '-shm'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testItSwitchesOnWalForeignKeysAndTheWaitingTime(): void
    {
        $db = $this->connect();

        $this->assertSame('wal', $db->query('PRAGMA journal_mode')->getRow()->journal_mode);
        $this->assertSame(1, (int) $db->query('PRAGMA foreign_keys')->getRow()->foreign_keys);
        $this->assertSame(5000, (int) $db->query('PRAGMA busy_timeout')->getRow()->timeout);
        $this->assertSame(1, (int) $db->query('PRAGMA synchronous')->getRow()->synchronous);
    }

    public function testForeignKeysAreEnforced(): void
    {
        $db = $this->connect();
        $db->query('CREATE TABLE a (id INTEGER PRIMARY KEY)');
        $db->query('CREATE TABLE b (id INTEGER PRIMARY KEY, a_id INTEGER NOT NULL REFERENCES a(id) ON DELETE CASCADE)');
        $db->query('INSERT INTO a (id) VALUES (1)');
        $db->query('INSERT INTO b (id, a_id) VALUES (1, 1)');

        $db->query('DELETE FROM a WHERE id = 1');
        $this->assertSame(0, $db->table('b')->countAllResults());

        $this->expectException(\Throwable::class);
        $db->query('INSERT INTO b (id, a_id) VALUES (2, 99)');
    }

    public function testTheFunctionsExistOnTheConnection(): void
    {
        $db = $this->connect();

        $this->assertSame('dirilis ertugrul kudus', $db->query("SELECT pms_fold('Diriliş Ertuğrul KUDÜS') AS v")->getRow()->v);
        $this->assertSame(1, (int) $db->query("SELECT 'Las Fierbinti S30E01' REGEXP 'S\d+E\d+' AS v")->getRow()->v);
        $this->assertSame(1, (int) $db->query("SELECT regexp('E\d+', 'S30E01') AS v")->getRow()->v);
        $this->assertSame(0, (int) $db->query("SELECT regexp('^Z', 'S30E01') AS v")->getRow()->v);
        $this->assertNull($db->query('SELECT pms_fold(NULL) AS v')->getRow()->v);
    }

    #[DataProvider('names')]
    public function testFoldingMatchesWhatTheSearchExpects(string $name, string $expected): void
    {
        $this->assertSame($expected, Folding::fold($name));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'romanian' => ['Ștefan și Țară', 'stefan si tara'];
        yield 'turkish' => ['Kuruluş Osman – Diriliş ISPARTA ıi İ', 'kurulus osman – dirilis isparta ii i'];
        yield 'french' => ['Amélie à l’œuvre', 'amelie a l’oeuvre'];
        yield 'german and nordic' => ['Straße Ærø', 'strasse aero'];
        yield 'polish' => ['Łódź', 'lodz'];
        yield 'plain' => ['The Godfather', 'the godfather'];
        yield 'empty' => ['', ''];
    }

    public function testASecondConnectionReadsWhileTheFirstWrites(): void
    {
        $writer = $this->connect();
        $writer->query('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
        $writer->query("INSERT INTO t (v) VALUES ('before')");

        $reader = $this->connect();
        $writer->transStart();
        $writer->query("INSERT INTO t (v) VALUES ('inside')");

        // WAL: the reader sees the last committed state and does not wait.
        $this->assertSame(1, $reader->table('t')->countAllResults());

        $writer->transComplete();
        $this->assertSame(2, $reader->table('t')->countAllResults());
    }

    public function testAWaitingWriterFailsAfterTheTimeInsteadOfHanging(): void
    {
        $first = $this->connect();
        $first->query('CREATE TABLE t (id INTEGER PRIMARY KEY)');

        $second = $this->connect(['busyTimeout' => 100]);
        $first->query('BEGIN IMMEDIATE');

        $started = microtime(true);

        try {
            $second->query('BEGIN IMMEDIATE');
            $this->fail('A second writer got the lock.');
        } catch (\Throwable) {
            $this->assertLessThan(2.0, microtime(true) - $started);
        } finally {
            $first->query('ROLLBACK');
        }
    }

    public function testAnInMemoryDatabaseNeedsNoWal(): void
    {
        $db = $this->connect(['database' => ':memory:']);

        $this->assertSame('memory', $db->query('PRAGMA journal_mode')->getRow()->journal_mode);
    }

    public function testAnUpsertWorksAndInsertIdReplacesReturning(): void
    {
        $db = $this->connect();
        $db->query('CREATE TABLE k (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, n INTEGER NOT NULL DEFAULT 0)');

        $db->query("INSERT INTO k (name) VALUES ('a')");
        $this->assertSame(1, (int) $db->insertID());

        $db->query("INSERT INTO k (name, n) VALUES ('a', 5) ON CONFLICT (name) DO UPDATE SET n = excluded.n");
        $this->assertSame(5, (int) $db->table('k')->where('name', 'a')->get()->getRow()->n);
        $this->assertSame(1, $db->table('k')->countAllResults());
    }

    public function testASingleRowInsertAnswersWithReturningWithoutRunningTwice(): void
    {
        $db = $this->connect();
        $db->query('CREATE TABLE k (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');

        $row = $db->query("INSERT INTO k (name) VALUES ('a') RETURNING id, name")->getRowArray();
        $this->assertSame(['id' => 1, 'name' => 'a'], $row);
        $this->assertSame(1, $db->table('k')->countAllResults());

        // Nothing inserted: an empty answer.
        $this->assertSame([], $db->query("INSERT INTO k (name) VALUES ('a') ON CONFLICT DO NOTHING RETURNING id")->getResultArray());
        $this->assertSame(1, $db->table('k')->countAllResults());
    }

    public function testOtherStatementsWithReturningAreRefused(): void
    {
        $db = $this->connect();
        $db->query('CREATE TABLE k (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');
        $db->query("INSERT INTO k (name) VALUES ('a')");

        foreach (
            [
            "UPDATE k SET name = 'b' RETURNING id",
            'DELETE FROM k RETURNING id',
            "INSERT INTO k (name) VALUES ('a') ON CONFLICT (name) DO UPDATE SET name = 'a' RETURNING id",
            ] as $sql
        ) {
            try {
                $db->query($sql);
                $this->fail('A statement with RETURNING ran: ' . $sql);
            } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
                $this->assertStringContainsString('RETURNING', $e->getMessage());
            }
        }

        $this->assertSame('a', $db->table('k')->get()->getRow()->name);
    }

    public function testTheWordReturningInsideAValueIsOnlyText(): void
    {
        $db = $this->connect();
        $db->query('CREATE TABLE k (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE)');
        $db->query("INSERT INTO k (name) VALUES ('a')");

        $db->query('UPDATE k SET name = ? WHERE id = 1', ["A soldier returning home. Don't stop"]);
        $this->assertSame("A soldier returning home. Don't stop", $db->table('k')->get()->getRow()->name);

        $row = $db->query('INSERT INTO k (name) VALUES (?) RETURNING id, name', ['Returning DO UPDATE returning'])->getRowArray();
        $this->assertSame(['id' => 2, 'name' => 'Returning DO UPDATE returning'], $row);
    }

    public function testTheConfiguredGroupUsesThisDriver(): void
    {
        $config = new Database();

        $this->assertSame('App\Database\Sqlite', $config->default['DBDriver']);
        $this->assertSame(5000, $config->default['busyTimeout']);
    }

    public function testATransactionBeginsAsTheOnlyWriter(): void
    {
        $first  = $this->connect();
        $second = $this->connect();
        $first->query('CREATE TABLE t (id INTEGER)');
        $second->query('PRAGMA busy_timeout = 100');

        $first->transBegin();

        try {
            $this->expectException(\SQLite3Exception::class);
            $this->expectExceptionMessage('locked');
            $second->transBegin();
        } finally {
            $first->transRollback();
        }
    }

    public function testAWaitingTransactionGetsItsTurn(): void
    {
        $first  = $this->connect();
        $second = $this->connect();
        $first->query('CREATE TABLE t (id INTEGER)');

        $first->transBegin();
        $first->query('INSERT INTO t VALUES (1)');
        $first->transCommit();

        $second->transBegin();
        $second->query('INSERT INTO t VALUES (2)');
        $second->transCommit();

        $this->assertSame(2, (int) $first->query('SELECT count(*) AS n FROM t')->getRow()->n);
    }

    /** @param array<string, mixed> $override */
    private function connect(array $override = []): BaseConnection
    {
        $params = array_merge((new Database())->default, ['database' => $this->file], $override);

        return Database::connect($params, false);
    }
}
