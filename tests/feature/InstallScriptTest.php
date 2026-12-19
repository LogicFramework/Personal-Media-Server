<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * What install.sh does when the new version does not start, run against a stand-in for `docker`.
 *
 * @internal
 */
final class InstallScriptTest extends CIUnitTestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('install.sh needs a Linux shell.');
        }

        $this->base = sys_get_temp_dir() . '/pms-install-' . bin2hex(random_bytes(6));

        foreach (['app', 'bin', 'media'] as $directory) {
            mkdir("{$this->base}/{$directory}", 0700, true);
        }

        copy(ROOTPATH . 'install.sh', "{$this->base}/app/install.sh");
        file_put_contents(
            "{$this->base}/app/.env",
            "PMS_MEDIA_PATH=\"{$this->base}/media\"\nPMS_BIND=\"127.0.0.1\"\nPMS_HTTP_PORT=\"7890\"\nPMS_HTTPS_PORT=\"8443\"\n",
        );
        file_put_contents("{$this->base}/bin/docker", <<<'SH'
            #!/bin/sh
            echo "$*" >> "$FAKE_LOG"
            case "$*" in
                *" logs "*) cat "$FAKE_LOG_TEXT" ;;
                *"up -d --build"*) [ -n "$FAKE_UP_OK" ] || exit 1 ;;
            esac
            exit 0
            SH);
        chmod("{$this->base}/bin/docker", 0700);
    }

    protected function tearDown(): void
    {
        if ($this->base !== '') {
            exec('rm -rf ' . escapeshellarg($this->base));
        }

        parent::tearDown();
    }

    public function testAStartThatStoppedAtItsBackupGoesBackToThePreviousVersion(): void
    {
        [$status, $calls] = $this->install('pms-backup: the SQLite copy is damaged' . "\n" . 'The backup failed, so the database was not changed.');

        $this->assertSame(1, $status);
        $this->assertStringContainsString('tag pms-server pms-server:previous', $calls);
        $this->assertStringContainsString('tag pms-server:previous pms-server', $calls);
        $this->assertStringContainsString('up -d --no-build --force-recreate --wait', $calls);
    }

    public function testAStartThatFailedAfterTheDatabaseWasTouchedReplacesNothing(): void
    {
        [$status, $calls] = $this->install('Migration 2026-12-18 failed');

        $this->assertSame(1, $status);
        $this->assertStringNotContainsString('--no-build', $calls);
        $this->assertStringNotContainsString('tag pms-server:previous pms-server', $calls);
    }

    public function testARevisionWhoseChecksFailedIsNotInstalled(): void
    {
        file_put_contents("{$this->base}/bin/curl", "#!/bin/sh\necho '{\"workflow_runs\": [{\"conclusion\": \"failure\"}]}'\n");
        chmod("{$this->base}/bin/curl", 0700);
        file_put_contents("{$this->base}/bin/git", "#!/bin/sh\necho 0123456789abcdef0123456789abcdef01234567\n");
        chmod("{$this->base}/bin/git", 0700);

        [$status, $calls] = $this->install('');

        $this->assertSame(1, $status);
        $this->assertStringNotContainsString('up -d', $calls);
    }

    public function testASuccessfulInstallEndsWithTheAddress(): void
    {
        [$status, $calls, $output] = $this->install('', true);

        $this->assertSame(0, $status);
        $lines = array_values(array_filter(explode("\n", trim($output)), static fn (string $line): bool => trim($line, " =") !== ''));
        $block = array_slice($lines, (int) array_search('  Personal Media Server is running', $lines, true));
        $this->assertSame('  Open:            http://localhost:7890/', $block[1]);
        $this->assertSame('  Administration:  http://localhost:7890/admin', $block[2]);
        $this->assertSame('  Version:         unknown', $block[3]);
        $this->assertSame('  Reachable from:  this computer only', $block[4]);
        $this->assertStringContainsString('git pull && bash install.sh', $block[5]);
        $this->assertSame('  Update button:   off: this computer has no crontab', $block[6]);
        $this->assertStringStartsWith('  Checks:          could not be run', $block[7]);
        $this->assertStringContainsString('pms:doctor --brief', $calls);
    }

    public function testTheUpdateScriptIsAddedToCronOnceWhenEnvSaysOn(): void
    {
        $crontab = "{$this->base}/crontab.txt";
        file_put_contents($crontab, "0 3 * * * /usr/local/bin/backup\n");
        file_put_contents("{$this->base}/bin/crontab", "#!/bin/sh\nif [ \"\$1\" = -l ]; then cat '{$crontab}'; else cat > '{$crontab}'; fi\n");
        chmod("{$this->base}/bin/crontab", 0700);
        file_put_contents("{$this->base}/app/.env", "PMS_UPDATER=\"on\"\n", FILE_APPEND);

        [, , $output] = $this->install('', true);
        $this->install('', true);

        $lines = file($crontab, FILE_IGNORE_NEW_LINES);
        $this->assertSame('0 3 * * * /usr/local/bin/backup', $lines[0]);
        $this->assertCount(2, $lines);
        $this->assertStringContainsString("bash '{$this->base}/app/deploy/update/pms-update.sh'", $lines[1]);
        $this->assertStringStartsWith('* * * * * ', $lines[1]);
        $this->assertStringContainsString('  Update button:   on', $output);
    }

    public function testWithoutATerminalOrAnAnswerCronIsLeftAlone(): void
    {
        $crontab = "{$this->base}/crontab.txt";
        file_put_contents($crontab, '');
        file_put_contents("{$this->base}/bin/crontab", "#!/bin/sh\nif [ \"\$1\" = -l ]; then cat '{$crontab}'; else cat > '{$crontab}'; fi\n");
        chmod("{$this->base}/bin/crontab", 0700);

        [, , $output] = $this->install('', true);

        $this->assertSame('', file_get_contents($crontab));
        $this->assertStringContainsString('  Update button:   off: update with the command below', $output);
    }

    /**
     * @return array{int, string, string} exit status, the docker calls and what the script printed
     */
    private function install(string $containerLog, bool $starts = false): array
    {
        file_put_contents("{$this->base}/log.txt", $containerLog);
        $process = proc_open(['bash', "{$this->base}/app/install.sh"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, [
            'PATH'          => "{$this->base}/bin:/usr/local/bin:/usr/bin:/bin",
            'FAKE_LOG'      => "{$this->base}/calls.txt",
            'FAKE_LOG_TEXT' => "{$this->base}/log.txt",
            'FAKE_UP_OK'    => $starts ? '1' : '',
        ]);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string) file_get_contents("{$this->base}/calls.txt"), $output];
    }
}
