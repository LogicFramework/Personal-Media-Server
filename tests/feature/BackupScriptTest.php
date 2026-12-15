<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;
use SQLite3;

/**
 * Safety rules of deploy/backup/pms-backup.sh, run against a real SQLite file.
 *
 * @internal
 */
final class BackupScriptTest extends CIUnitTestCase
{
    private const SECRET = 'Sup3r-Secret-Value';

    private string $base = '';

    private string $database = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('The backup script needs a Linux shell and GNU tools.');
        }

        $this->base = sys_get_temp_dir() . '/pms-backup-' . bin2hex(random_bytes(6));

        foreach (['app/writable/uploads', 'media/Movies', 'backups'] as $directory) {
            mkdir("{$this->base}/{$directory}", 0700, true);
        }

        $this->database = $this->sqlite();
        file_put_contents("{$this->base}/app/writable/uploads/avatar.webp", 'avatar');
        file_put_contents("{$this->base}/media/Movies/film.mkv", 'film');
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

        foreach (['database.sqlite', 'uploads.tar.gz', 'config.tar.gz', 'manifest.txt', 'SHA256SUMS'] as $file) {
            $this->assertSame(0600, fileperms("{$backup}/{$file}") & 0777, $file);
        }

        $this->assertStringContainsString('uploads/avatar.webp', $this->command(['tar', '-tzf', "{$backup}/uploads.tar.gz"])[1]);
        $this->assertStringContainsString('./.env', $this->command(['tar', '-tzf', "{$backup}/config.tar.gz"])[1]);
        $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents("{$backup}/manifest.txt"));
        $this->assertSame(0, $this->script(['verify', $backup])[0]);
    }

    public function testDownloadedSubtitlesAreSavedAndRestored(): void
    {
        $store = "{$this->base}/app/writable/subtitles";
        mkdir("{$store}/ab", 0750, true);
        file_put_contents("{$store}/ab/one.srt", 'one');
        file_put_contents("{$store}/ab/partial.srt.123.tmp", 'half');

        [$status, $output] = $this->script(['backup']);
        $this->assertSame(0, $status, $output);
        $backup = $this->backups()[0];
        $listing = $this->command(['tar', '-tzf', "{$backup}/subtitles.tar.gz"])[1];
        $this->assertStringContainsString('./ab/one.srt', $listing);
        $this->assertStringNotContainsString('.tmp', $listing);
        $this->assertSame(0600, fileperms("{$backup}/subtitles.tar.gz") & 0777);
        $this->assertSame(0, $this->script(['verify', $backup])[0]);

        file_put_contents("{$store}/ab/one.srt", 'changed');
        file_put_contents("{$store}/ab/later.srt", 'later');
        [$status, $output] = $this->script(['restore', $backup, '--yes', '--replace']);

        $this->assertSame(0, $status, $output);
        $this->assertSame('one', file_get_contents("{$store}/ab/one.srt"));
        $this->assertFileDoesNotExist("{$store}/ab/later.srt");
        $this->assertCount(1, glob("{$store}.before-restore-*"));
        $this->assertSame([], glob("{$this->base}/app/writable/.restore-subtitles.*"));

        unlink("{$backup}/subtitles.tar.gz");
        [$status, $output] = $this->script(['verify', $backup]);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('subtitles.tar.gz is missing', $output);
    }

    public function testASubtitlesFolderElsewhereIsSavedButNeverRestoredIntoMedia(): void
    {
        $store = "{$this->base}/elsewhere";
        mkdir($store);
        file_put_contents("{$store}/two.vtt", 'two');
        $environment = ['pms_subtitlesPath' => $store];

        [$status, $output] = $this->script(['backup'], $environment);
        $this->assertSame(0, $status, $output);
        $backup = $this->backups()[0];
        $this->assertStringContainsString('./two.vtt', $this->command(['tar', '-tzf', "{$backup}/subtitles.tar.gz"])[1]);

        $before = $this->command(['find', "{$this->base}/media"])[1];
        [$status, $output] = $this->script(['restore', $backup, '--yes', '--replace'], ['pms_subtitlesPath' => "{$this->base}/media/subtitles"]);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('refusing to write inside the media root', $output);
        $this->assertSame($before, $this->command(['find', "{$this->base}/media"])[1]);
    }

    public function testABackupWithoutSubtitlesLeavesTheCurrentOnes(): void
    {
        $this->assertSame(0, $this->script(['backup'])[0]);
        $backup = $this->backups()[0];
        $this->assertFileDoesNotExist("{$backup}/subtitles.tar.gz");

        $store = "{$this->base}/app/writable/subtitles";
        mkdir($store);
        file_put_contents("{$store}/kept.srt", 'kept');
        [$status, $output] = $this->script(['restore', $backup, '--yes', '--replace']);

        $this->assertSame(0, $status, $output);
        $this->assertSame('kept', file_get_contents("{$store}/kept.srt"));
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

    public function testAFailedCopyLeavesNothingBehind(): void
    {
        [$status, $output] = $this->script(['backup'], ['PMS_PHP_BIN' => '/bin/false']);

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
        $this->assertSame(['.', '..', 'pms.db', 'uploads'], scandir("{$this->base}/media/writable"));

        file_put_contents("{$backup}/database.sqlite", 'x', FILE_APPEND);
        [$status, $output] = $this->script(['restore', $backup, '--yes']);
        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('checksum mismatch', $output);
    }

    public function testSqliteBackupIsAConsistentCopyWithoutSessions(): void
    {
        $database = $this->database;
        // A second connection keeps writing into the log while the backup runs.
        $writer = new SQLite3($database);
        $writer->exec("INSERT INTO titles (name) VALUES ('Late')");

        [$status, $output] = $this->script(['backup'], $this->sqliteEnvironment($database));

        $this->assertSame(0, $status, $output);
        $backup = $this->backups()[0];
        $this->assertFileExists("{$backup}/database.sqlite");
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

    public function testABackupHoldsNoDeviceNorItsToken(): void
    {
        $db = new SQLite3($this->database);
        $db->exec('CREATE TABLE auth_identities (id INTEGER PRIMARY KEY, type TEXT)');
        $db->exec('CREATE TABLE devices (id INTEGER PRIMARY KEY, identity_id INTEGER REFERENCES auth_identities(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE device_pairings (id INTEGER PRIMARY KEY)');
        $db->exec("INSERT INTO auth_identities (id, type) VALUES (1, 'email_password'), (2, 'access_token')");
        $db->exec('INSERT INTO devices (identity_id) VALUES (2)');
        $db->exec('INSERT INTO device_pairings (id) VALUES (1)');

        [$status, $output] = $this->script(['backup']);
        $this->assertSame(0, $status, $output);

        $copy = new SQLite3($this->backups()[0] . '/database.sqlite', SQLITE3_OPEN_READONLY);
        $this->assertSame(0, $copy->querySingle('SELECT count(*) FROM devices'));
        $this->assertSame(0, $copy->querySingle('SELECT count(*) FROM device_pairings'));
        // Passwords stay; only the tokens go.
        $this->assertSame('email_password', $copy->querySingle('SELECT group_concat(type) FROM auth_identities'));
        // The live database keeps its devices signed in.
        $this->assertSame(1, $db->querySingle('SELECT count(*) FROM devices'));
        $this->assertSame(2, $db->querySingle('SELECT count(*) FROM auth_identities'));
    }

    public function testWhatDependsOnADeviceGoesWithItSoTheCopyKeepsItsForeignKeys(): void
    {
        $db = new SQLite3($this->database);
        $db->exec('CREATE TABLE auth_identities (id INTEGER PRIMARY KEY, type TEXT)');
        $db->exec('CREATE TABLE devices (id INTEGER PRIMARY KEY, identity_id INTEGER REFERENCES auth_identities(id) ON DELETE CASCADE)');
        $db->exec('CREATE TABLE refresh_tokens (id INTEGER PRIMARY KEY, device_id INTEGER NOT NULL REFERENCES devices(id) ON DELETE CASCADE)');
        $db->exec("INSERT INTO auth_identities (id, type) VALUES (1, 'email_password'), (2, 'access_token')");
        $db->exec('INSERT INTO devices (id, identity_id) VALUES (1, 2)');
        $db->exec('INSERT INTO refresh_tokens (device_id) VALUES (1)');

        [$status, $output] = $this->script(['backup']);
        $this->assertSame(0, $status, $output);

        $copy = new SQLite3($this->backups()[0] . '/database.sqlite', SQLITE3_OPEN_READONLY);
        $this->assertSame(0, $copy->querySingle('SELECT count(*) FROM refresh_tokens'));
        $this->assertSame(1, $db->querySingle('SELECT count(*) FROM refresh_tokens'));
    }

    public function testTheDailyLoopLeavesWordOfItsLastRunForTheHealthCheck(): void
    {
        mkdir("{$this->base}/backups/pms-20261215T100000Z", 0700);
        mkdir("{$this->base}/backups/pms-20261216T100000Z.partial", 0700);
        touch("{$this->base}/backups/pms-20261215T100000Z", 1_800_000_000);
        touch("{$this->base}/backups/pms-20261216T100000Z.partial", 1_800_090_000);
        $status = "{$this->base}/status/backup";

        // Only the two functions: the rest of the script starts real work.
        [$code, $output] = $this->command([
            'bash', '-c',
            'eval "$(sed -n "/^previous()/,/^}/p;/^record()/,/^}/p" "$1")"; PMS_BACKUP_PATH="$2"; status_file="$3"; '
            . 'trial_at=1800000500; trial_result=ok; record failed; trial_at=; trial_result=; record failed; cat "$3"; stat -c %a "$3"',
            'x', ROOTPATH . 'docker/aio/backup.sh', "{$this->base}/backups", $status,
        ], ['PATH' => '/usr/local/bin:/usr/bin:/bin']);

        $this->assertSame(0, $code, $output);
        // The newest complete backup counts; one still being written does not.
        $this->assertStringContainsString("last_success=1800000000\n", $output);
        $this->assertStringContainsString("last_result=failed\n", $output);
        // The weekly test restore is remembered by the runs that make no new one.
        $this->assertStringContainsString("last_trial=1800000500\nlast_trial_result=ok\n", $output);
        $this->assertMatchesRegularExpression('/last_attempt=\d{10}\n/', $output);
        $this->assertStringEndsWith("644\n", $output);
    }

    public function testATrialRestoreOpensTheBackupAwayFromEverythingLive(): void
    {
        $this->assertSame(0, $this->script(['backup'])[0]);
        $backup = $this->backups()[0];
        mkdir("{$this->base}/trial");
        $before = [sha1_file($this->database), file_get_contents("{$this->base}/app/writable/uploads/avatar.webp")];

        [$status, $output] = $this->script(['trial', $backup], ['PMS_TRIAL_DIR' => "{$this->base}/trial"]);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('trial restore succeeded', $output);
        $this->assertSame($before, [sha1_file($this->database), file_get_contents("{$this->base}/app/writable/uploads/avatar.webp")]);
        $this->assertSame([], glob("{$this->base}/trial/*"), 'the scratch folder is removed');
        $this->assertSame([], glob("{$this->base}/app/writable/.restore.*"));
    }

    public function testATrialRestoreOfADamagedBackupFailsAndLeavesNothing(): void
    {
        $this->assertSame(0, $this->script(['backup'])[0]);
        $backup = $this->backups()[0];
        file_put_contents("{$backup}/uploads.tar.gz", 'not an archive');
        mkdir("{$this->base}/trial");

        [$status] = $this->script(['trial', $backup], ['PMS_TRIAL_DIR' => "{$this->base}/trial"]);

        $this->assertNotSame(0, $status);
        $this->assertSame([], glob("{$this->base}/trial/*"));
    }

    public function testSqliteRestoreReplacesTheFileAndKeepsTheOldOne(): void
    {
        $database = $this->database;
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
        $database = $this->database;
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
        $database = $this->database;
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

    public function testADatabaseThatIsNotSqliteIsRefused(): void
    {
        file_put_contents("{$this->base}/app/.env", "database.default.DBDriver = Postgre
pms.mediaRoots = main:{$this->base}/media
");

        [$status, $output] = $this->script(['backup']);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('only SQLite is supported', $output);
        $this->assertSame([], $this->backups());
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
            'database.default.password = "' . self::SECRET . '"',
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
            'PMS_PHP_BIN'     => PHP_BINARY,
            'PMS_SQLITE_PATH' => $this->database,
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
