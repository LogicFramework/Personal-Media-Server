<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Safety rules of deploy/backup/pms-backup.sh. The PostgreSQL tools are stand-ins here;
 * the real dump and restore are rehearsed by hand (docs/DEPLOYMENT.md, "Backups").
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
