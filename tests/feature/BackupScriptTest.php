<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;
use SQLite3;

/**
 * Safety rules of deploy/backup/pms-backup.sh. The PostgreSQL tools are stand-ins here (the real
 * dump and restore are rehearsed by hand, docs/DEPLOYMENT.md, "Backups"); SQLite is real.
 *
 * @internal
 */
final class BackupScriptTest extends CIUnitTestCase
{
    private const SECRET = 'Sup3r-Secret-Value';

    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('The backup script needs a Linux shell and GNU tools.');
        }

        $this->base = sys_get_temp_dir() . '/pms-backup-' . bin2hex(random_bytes(6));

        foreach (['app/writable/uploads', 'media/Movies', 'backups', 'bin'] as $directory) {
            mkdir("{$this->base}/{$directory}", 0700, true);
        }

        file_put_contents("{$this->base}/app/.env", implode("\n", [
            "database.default.database = 'pms'",
            'database.default.password = "' . self::SECRET . '"',
            "pms.mediaRoots = main:{$this->base}/media",
            'encryption.key = ' . self::SECRET,
        ]) . "\n");
        file_put_contents("{$this->base}/app/writable/uploads/avatar.webp", 'avatar');
        file_put_contents("{$this->base}/media/Movies/film.mkv", 'film');

        $this->stub('pg_dump', 'for a in "$@"; do case "$a" in --file=*) echo dump > "${a#--file=}";; esac; done');
        $this->stub('pg_restore', 'exit 0');
        $this->stub('psql', 'echo 18');
    }

    protected function tearDown(): void
    {
        if ($this->base !== '') {
            $this->remove($this->base);
        }

        parent::tearDown();
    }

    public function testBackupHoldsUploadsAndConfigurationAndPrintsNoSecret(): void
    {
        [$status, $output] = $this->script(['backup']);

        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString(self::SECRET, $output);

        $backup = $this->backups()[0];
        $this->assertSame(0700, fileperms($backup) & 0777);

        foreach (['database.dump', 'uploads.tar.gz', 'config.tar.gz', 'manifest.txt', 'SHA256SUMS'] as $file) {
            $this->assertSame(0600, fileperms("{$backup}/{$file}") & 0777, $file);
        }

        $this->assertStringContainsString('uploads/avatar.webp', $this->command(['tar', '-tzf', "{$backup}/uploads.tar.gz"])[1]);
        $this->assertStringContainsString('./.env', $this->command(['tar', '-tzf', "{$backup}/config.tar.gz"])[1]);
        $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents("{$backup}/manifest.txt"));
        $this->assertSame(0, $this->script(['verify', $backup])[0]);
    }

    public function testNothingIsWrittenUnderAMediaRoot(): void
    {
        symlink("{$this->base}/media/Movies", "{$this->base}/innocent");
        $before = $this->command(['find', "{$this->base}/media"])[1];

        foreach (['media', 'media/Movies', 'innocent'] as $destination) {
            [$status, $output] = $this->script(['backup'], ['PMS_BACKUP_PATH' => "{$this->base}/{$destination}"]);

            $this->assertNotSame(0, $status, $destination);
            $this->assertStringContainsString('refusing to write inside the media root', $output);
        }

        $this->assertSame($before, $this->command(['find', "{$this->base}/media"])[1]);
    }

    public function testMediaRootsFromTheEnvironmentAreProtectedToo(): void
    {
        [$status, $output] = $this->script(['backup'], ['pms_mediaRoots' => "other:{$this->base}/backups"]);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('refusing to write inside the media root', $output);
        $this->assertSame([], $this->backups());
    }

    public function testRefusesTheApplicationDirectoryAndUnknownMediaRoots(): void
    {
        [$status, $output] = $this->script(['backup'], ['PMS_BACKUP_PATH' => "{$this->base}/app/writable"]);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('the application directory', $output);

        file_put_contents("{$this->base}/app/.env", "database.default.database = pms\n");
        [$status, $output] = $this->script(['backup']);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('pms.mediaRoots is not set', $output);
        $this->assertSame([], $this->backups());
    }

    public function testAFailedDumpLeavesNothingBehind(): void
    {
        $this->stub('pg_dump', 'exit 1');

        [$status, $output] = $this->script(['backup']);

        $this->assertNotSame(0, $status);
        $this->assertStringNotContainsString(self::SECRET, $output);
        $this->assertSame(['.', '..'], scandir("{$this->base}/backups"));
    }

    public function testOnlyOldCompleteBackupsArePruned(): void
    {
        foreach (['pms-20200101T000000Z', 'pms-20200102T000000Z', 'pms-20200103T000000Z'] as $name) {
            mkdir("{$this->base}/backups/{$name}");
            file_put_contents("{$this->base}/backups/{$name}/manifest.txt", "format=1\n");
        }

        mkdir("{$this->base}/backups/pms-19990101T000000Z");
        mkdir("{$this->base}/backups/unrelated");

        [$status, $output] = $this->script(['backup'], ['PMS_BACKUP_KEEP' => '2']);

        $this->assertSame(0, $status, $output);
        $left = array_map(basename(...), glob("{$this->base}/backups/*"));
        $this->assertCount(4, $left);
        $this->assertContains('pms-19990101T000000Z', $left);
        $this->assertContains('pms-20200103T000000Z', $left);
        $this->assertContains('unrelated', $left);
    }

    public function testRestoreRefusesDamagedUnconfirmedAndMediaTargets(): void
    {
        $this->assertSame(0, $this->script(['backup'])[0]);
        $backup = $this->backups()[0];

        [$status, $output] = $this->script(['restore', $backup]);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('--yes', $output);

        rename("{$this->base}/app/writable", "{$this->base}/media/writable");
        symlink("{$this->base}/media/writable", "{$this->base}/app/writable");
        [$status, $output] = $this->script(['restore', $backup, '--yes']);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('refusing to write inside the media root', $output);
        $this->assertSame(['.', '..', 'uploads'], scandir("{$this->base}/media/writable"));

        file_put_contents("{$backup}/database.dump", 'x', FILE_APPEND);
        [$status, $output] = $this->script(['restore', $backup, '--yes']);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('checksum mismatch', $output);
    }

    public function testSqliteBackupIsAConsistentCopyWithoutSessions(): void
    {
        $database = $this->sqlite();
        // A second connection keeps writing into the log while the backup runs.
        $writer = new SQLite3($database);
        $writer->exec("INSERT INTO titles (name) VALUES ('Late')");

        [$status, $output] = $this->script(['backup'], $this->sqliteEnvironment($database));

        $this->assertSame(0, $status, $output);
        $backup = $this->backups()[0];
        $this->assertFileExists("{$backup}/database.sqlite");
        $this->assertFileDoesNotExist("{$backup}/database.dump");
        $this->assertSame(0600, fileperms("{$backup}/database.sqlite") & 0777);
        $this->assertStringContainsString('sqlite=', (string) file_get_contents("{$backup}/manifest.txt"));
        $this->assertStringContainsString('migration=App 2026-01-01-000000', (string) file_get_contents("{$backup}/manifest.txt"));
        $this->assertSame(0, $this->script(['verify', $backup], $this->sqliteEnvironment($database))[0]);

        $copy = new SQLite3("{$backup}/database.sqlite", SQLITE3_OPEN_READONLY);
        $this->assertSame(2, $copy->querySingle('SELECT count(*) FROM titles'));
        $this->assertSame(0, $copy->querySingle('SELECT count(*) FROM ci_sessions'));
        $this->assertSame(0, $copy->querySingle('SELECT count(*) FROM playback_sessions'));
        $this->assertSame('delete', $copy->querySingle('PRAGMA journal_mode'));
        // The live database keeps its sessions.
        $this->assertSame(1, $writer->querySingle('SELECT count(*) FROM ci_sessions'));
    }

    public function testSqliteRestoreReplacesTheFileAndKeepsTheOldOne(): void
    {
        $database = $this->sqlite();
        $this->assertSame(0, $this->script(['backup'], $this->sqliteEnvironment($database))[0]);
        $backup = $this->backups()[0];

        $db = new SQLite3($database);
        $db->exec("INSERT INTO titles (name) VALUES ('After the backup')");
        $db->close();

        [$status, $output] = $this->script(['restore', $backup, '--yes'], $this->sqliteEnvironment($database));
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('--replace', $output);

        [$status, $output] = $this->script(['restore', $backup, '--yes', '--replace'], $this->sqliteEnvironment($database));
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString(self::SECRET, $output);

        $db = new SQLite3($database);
        $this->assertSame(1, $db->querySingle('SELECT count(*) FROM titles'));
        $this->assertSame(0, $db->querySingle('SELECT count(*) FROM ci_sessions'));
        $db->close();
        $kept = glob("{$database}.before-restore-*");
        $this->assertCount(1, array_filter($kept, static fn (string $file): bool => ! str_ends_with($file, '-wal') && ! str_ends_with($file, '-shm')));
        $this->assertFileDoesNotExist("{$database}-wal");
        $this->assertFileDoesNotExist("{$database}.restoring");
        $this->assertSame('avatar', file_get_contents("{$this->base}/app/writable/uploads/avatar.webp"));
    }

    public function testSqliteRestoreIntoAMissingFileAndRefusesAStrayLog(): void
    {
        $database = $this->sqlite();
        $this->assertSame(0, $this->script(['backup'], $this->sqliteEnvironment($database))[0]);
        $backup = $this->backups()[0];
        foreach (glob("{$database}*") as $file) {
            unlink($file);
        }

        file_put_contents("{$database}-wal", 'stale');
        [$status, $output] = $this->script(['restore', $backup, '--yes'], $this->sqliteEnvironment($database));
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('log files remain', $output);

        unlink("{$database}-wal");
        $this->assertSame(0, $this->script(['restore', $backup, '--yes'], $this->sqliteEnvironment($database))[0]);
        $this->assertSame(1, (new SQLite3($database))->querySingle('SELECT count(*) FROM titles'));
    }

    public function testSqliteRestoreRefusesADamagedCopyAndAWriterInTheWay(): void
    {
        $database = $this->sqlite();
        $this->assertSame(0, $this->script(['backup'], $this->sqliteEnvironment($database))[0]);
        $backup = $this->backups()[0];

        $writer = new SQLite3($database);
        $writer->exec('BEGIN IMMEDIATE');
        [$status, $output] = $this->script(['restore', $backup, '--yes', '--replace'], $this->sqliteEnvironment($database));
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('in use', $output);
        $writer->exec('ROLLBACK');
        $writer->close();

        file_put_contents("{$backup}/database.sqlite", 'x', FILE_APPEND);
        [$status, $output] = $this->script(['restore', $backup, '--yes', '--replace'], $this->sqliteEnvironment($database));
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('checksum mismatch', $output);
        $this->assertSame(1, (new SQLite3($database))->querySingle('SELECT count(*) FROM titles') - 0);
    }

    /** A database in WAL mode with one title, a session and a playback grant. */
    private function sqlite(): string
    {
        $path = "{$this->base}/app/writable/pms.db";
        $db   = new SQLite3($path);
        $db->exec('PRAGMA journal_mode = WAL');
        $db->exec('CREATE TABLE migrations (id INTEGER PRIMARY KEY, version TEXT, class TEXT, "group" TEXT, namespace TEXT, time INTEGER, batch INTEGER)');
        $db->exec("INSERT INTO migrations (version, class, namespace) VALUES ('2026-01-01-000000', 'X', 'App')");
        $db->exec('CREATE TABLE titles (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec('CREATE TABLE ci_sessions (id TEXT)');
        $db->exec('CREATE TABLE playback_sessions (id TEXT)');
        $db->exec("INSERT INTO titles (name) VALUES ('Film')");
        $db->exec("INSERT INTO ci_sessions VALUES ('a')");
        $db->exec("INSERT INTO playback_sessions VALUES ('b')");
        $db->close();

        file_put_contents("{$this->base}/app/.env", implode("\n", [
            "database.default.DBDriver = 'App\\Database\\Sqlite'",
            "database.default.database = '{$path}'",
            "pms.mediaRoots = main:{$this->base}/media",
            'encryption.key = ' . self::SECRET,
        ]) . "\n");

        return $path;
    }

    /** @return array<string, string> */
    private function sqliteEnvironment(string $database): array
    {
        return ['PMS_PHP_BIN' => PHP_BINARY, 'PMS_SQLITE_PATH' => $database];
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function script(array $arguments, array $environment = []): array
    {
        // A clean environment: the container's own database and media settings must not leak in.
        return $this->command(['sh', ROOTPATH . 'deploy/backup/pms-backup.sh', ...$arguments], $environment + [
            'PATH'            => '/usr/local/bin:/usr/bin:/bin',
            'PMS_APP_ROOT'    => "{$this->base}/app",
            'PMS_BACKUP_PATH' => "{$this->base}/backups",
            'PMS_PG_BIN'      => "{$this->base}/bin",
        ]);
    }

    /**
     * @param list<string>               $command
     * @param array<string, string>|null $environment
     *
     * @return array{int, string} exit status and combined output
     */
    private function command(array $command, ?array $environment = null): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $environment);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    /** @return list<string> */
    private function backups(): array
    {
        return glob("{$this->base}/backups/pms-*");
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents("{$this->base}/bin/{$name}", "#!/bin/sh\n{$body}\n");
        chmod("{$this->base}/bin/{$name}", 0700);
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->remove("{$path}/{$entry}");
            }

            rmdir($path);

            return;
        }

        unlink($path);
    }
}
