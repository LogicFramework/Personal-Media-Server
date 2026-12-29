<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The one-line installer for Windows (site/install.ps1). The dry run needs PowerShell, which the
 * PHP container does not have; what Windows PowerShell 5.1 cannot read is checked everywhere.
 *
 * @internal
 */
final class SiteInstallPowerShellTest extends CIUnitTestCase
{
    public function testItUsesNothingThatWindowsPowerShell5CannotRead(): void
    {
        $lines = [];

        foreach (file(ROOTPATH . 'site/install.ps1', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            // Without comments and without what is inside quotes.
            $code = (string) preg_replace(['/\'[^\']*\'/', '/"[^"]*"/', '/#.*$/'], ["''", '""', ''], $line);

            if (trim($code) !== '') {
                $lines[] = $code;
            }
        }

        $this->assertNotSame([], $lines);

        foreach ($lines as $code) {
            $this->assertDoesNotMatchRegularExpression('/&&|\|\||\?\?|\?\.|\?\[/', $code, $code);
            // The ternary operator came with PowerShell 7.
            $this->assertDoesNotMatchRegularExpression('/\)\s\?\s.+\s:\s/', $code, $code);
        }

        $script = (string) file_get_contents(ROOTPATH . 'site/install.ps1');
        // Windows PowerShell 5.1 hands a piped JSON array on as one object: the list is assigned first.
        $this->assertStringNotContainsString('| ConvertFrom-Json)', $script);
        // Lines of .env the installer does not own are written back as they were, never re-quoted.
        $this->assertStringContainsString('$envText += "$line`n"', $script);

        // A download cut off half-way must run nothing.
        $this->assertSame('Install-PersonalMediaServer', trim((string) end($lines)));
    }

    public function testItAsksTheSameQuestionsAndWritesTheSameSettingsAsTheShellScript(): void
    {
        $shell      = (string) file_get_contents(ROOTPATH . 'site/install.sh');
        $powershell = (string) file_get_contents(ROOTPATH . 'site/install.ps1');

        foreach (['PMS_DIR', 'PMS_MEDIA_PATH', 'PMS_LAN', 'PMS_TLS_DOMAIN', 'PMS_TLS_INTERNAL', 'PMS_BIND', 'PMS_HTTP_PORT', 'PMS_HTTPS_PORT', 'PMS_VERSION', 'PMS_DRY_RUN', 'compose.override.yaml', 'pms:setup:code --link --base', 'would run: docker compose pull', 'would run: docker compose up -d --wait', 'name: pms-server'] as $needle) {
            $this->assertStringContainsString($needle, $shell, $needle);
            $this->assertStringContainsString($needle, $powershell, $needle);
        }

        preg_match('/^MIN_VERSION=(\S+)$/m', $shell, $a);
        preg_match('/\$minVersion = \'([^\']+)\'/', $powershell, $b);
        $this->assertSame($a[1] ?? 'missing in sh', $b[1] ?? 'missing in ps1');
    }

    public function testADryRunWritesAndStartsNothing(): void
    {
        exec('command -v pwsh', $found, $missing);

        if ($missing !== 0) {
            $this->markTestSkipped('PowerShell (pwsh) is not installed here.');
        }

        $base = sys_get_temp_dir() . '/pms-ps-' . bin2hex(random_bytes(6));
        mkdir("{$base}/my films", 0700, true);
        mkdir("{$base}/bin", 0700, true);
        file_put_contents("{$base}/bin/docker", "#!/bin/sh\ncase \"\$*\" in \"compose ls\"*) echo '[]' ;; esac\nexit 0\n");
        chmod("{$base}/bin/docker", 0700);

        $process = proc_open(['pwsh', '-NoProfile', '-File', ROOTPATH . 'site/install.ps1'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, [
            'PATH'           => "{$base}/bin:/usr/local/bin:/usr/bin:/bin",
            'HOME'           => $base,
            'PMS_DIR'        => "{$base}/pms",
            'PMS_MEDIA_PATH' => "{$base}/my films",
            'PMS_LAN'        => 'no',
            'PMS_VERSION'    => '9.9.9',
            'PMS_DRY_RUN'    => '1',
        ]);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertStringContainsString("PMS_MEDIA_PATH=\"{$base}/my films\"", $output);
        $this->assertStringContainsString('PMS_BIND="127.0.0.1"', $output);
        $this->assertStringContainsString('would run: docker compose pull', $output);
        $this->assertStringContainsString('would run: docker compose up -d --wait', $output);
        $this->assertDirectoryDoesNotExist("{$base}/pms");

        exec('rm -rf ' . escapeshellarg($base));
    }
}
