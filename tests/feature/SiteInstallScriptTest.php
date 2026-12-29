<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The one-line installer (site/install.sh), run against stand-ins for `docker` and `curl`:
 * what it writes, what it starts, and what it refuses to touch.
 *
 * @internal
 */
final class SiteInstallScriptTest extends CIUnitTestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('install.sh needs a Linux shell.');
        }

        $this->base = sys_get_temp_dir() . '/pms-site-install-' . bin2hex(random_bytes(6));

        foreach (['home', 'bin', 'media', 'my films'] as $directory) {
            mkdir("{$this->base}/{$directory}", 0700, true);
        }

        file_put_contents("{$this->base}/releases.json", '[{"tag_name": "v9.9.9", "prerelease": true}]');
        copy(ROOTPATH . 'compose.image.yaml', "{$this->base}/compose.txt");
        file_put_contents("{$this->base}/ls.json", '[]');
        file_put_contents("{$this->base}/calls.txt", '');

        file_put_contents("{$this->base}/bin/docker", <<<'SH'
            #!/bin/sh
            echo "$*" >> "$FAKE_LOG"
            case "$*" in
                "compose ls"*) cat "$FAKE_LS" ;;
                *" logs "*) echo "the container said why" ;;
                *" pull") [ -z "$FAKE_PULL_FAIL" ] || exit 1 ;;
                *"up -d --wait"*) [ -z "$FAKE_UP_FAIL" ] || exit 1 ;;
                *"pms:setup:code --link"*) for last; do :; done; [ -n "$FAKE_HAS_ACCOUNT" ] || echo "${last%/}/setup#code=ab12-cd34-ef56-ab78" ;;
            esac
            exit 0
            SH);
        file_put_contents("{$this->base}/bin/curl", <<<'SH'
            #!/bin/sh
            echo "curl $*" >> "$FAKE_LOG"
            out=''
            url=''
            while [ $# -gt 0 ]; do
                case "$1" in
                    -o) out=$2; shift ;;
                    http*) url=$1 ;;
                esac
                shift
            done
            case "$url" in
                *api.github.com*) cat "$FAKE_RELEASES" ;;
                *compose.image.yaml) cat "$FAKE_COMPOSE" > "$out" ;;
                *) exit 22 ;;
            esac
            SH);
        chmod("{$this->base}/bin/docker", 0700);
        chmod("{$this->base}/bin/curl", 0700);
    }

    protected function tearDown(): void
    {
        if ($this->base !== '') {
            exec('rm -rf ' . escapeshellarg($this->base));
        }

        parent::tearDown();
    }

    public function testAFreshInstallWritesEnvAndComposeAndEndsWithTheSetupLink(): void
    {
        [$status, $calls, $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);

        $this->assertSame(0, $status, $output);
        $env = $this->env();
        $this->assertSame("{$this->base}/media", $env['PMS_MEDIA_PATH']);
        $this->assertSame('127.0.0.1', $env['PMS_BIND']);
        $this->assertSame('9.9.9', $env['PMS_VERSION']);
        $this->assertMatchesRegularExpression('/\A\d+\z/', $env['PMS_HTTP_PORT']);
        $this->assertArrayNotHasKey('PMS_TLS_DOMAIN', $env);
        $this->assertSame('0600', substr(sprintf('%o', fileperms("{$this->base}/home/pms/.env")), -4));
        $this->assertStringContainsString('name: pms-server', (string) file_get_contents("{$this->base}/home/pms/compose.yaml"));
        $this->assertStringContainsString('/v9.9.9/compose.image.yaml', $calls);
        $this->assertLessThan(strpos($calls, 'up -d --wait'), strpos($calls, ' pull'));
        $this->assertStringContainsString("Open:            http://localhost:{$env['PMS_HTTP_PORT']}/setup#code=ab12-cd34-ef56-ab78", $output);
        $this->assertStringContainsString('compose.override.yaml', $output);
        $this->assertStringContainsString('curl -fsSL https://personal-media.com/install.sh | bash', $output);
    }

    public function testNetworkAccessWritesTheCertificateSettings(): void
    {
        [$status, , $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'yes', 'PMS_TLS_DOMAIN' => '192.168.1.10']);

        $this->assertSame(0, $status, $output);
        $env = $this->env();
        $this->assertSame('0.0.0.0', $env['PMS_BIND']);
        $this->assertSame('true', $env['PMS_TLS_INTERNAL']);
        $this->assertSame('192.168.1.10', $env['PMS_TLS_DOMAIN']);
        $port = $env['PMS_HTTPS_PORT'] === '443' ? '' : ':' . $env['PMS_HTTPS_PORT'];
        $this->assertStringContainsString("https://192.168.1.10{$port}/setup#code=", $output);
        $this->assertStringContainsString('warns', $output);
    }

    public function testAnUpdateAsksNothingAndKeepsEnvButMovesTheVersion(): void
    {
        $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);
        file_put_contents("{$this->base}/home/pms/.env", "pms_extra=\"kept\"\n", FILE_APPEND);
        $before = $this->env();
        file_put_contents("{$this->base}/releases.json", '[{"tag_name": "v9.9.10"}]');
        file_put_contents("{$this->base}/calls.txt", '');

        [$status, $calls, $output] = $this->install(['FAKE_HAS_ACCOUNT' => '1']);

        $this->assertSame(0, $status, $output);
        // Everything else as it was (the order of the lines does not matter).
        $this->assertEquals(['PMS_VERSION' => '9.9.10'] + $before, $this->env());
        $this->assertSame('9.9.10', $this->env()['PMS_VERSION']);
        $this->assertSame('kept', $this->env()['pms_extra']);
        $this->assertStringContainsString('/v9.9.10/compose.image.yaml', $calls);
        // An account exists: the address, without a code.
        $this->assertStringContainsString("Open:            http://localhost:{$before['PMS_HTTP_PORT']}/\n", $output);
        $this->assertStringNotContainsString('#code=', $output);
    }

    public function testAnAnswerInTheEnvironmentBeatsEnv(): void
    {
        $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);

        $this->install(['PMS_LAN' => 'yes', 'PMS_TLS_DOMAIN' => 'nas.local']);
        $this->assertSame('0.0.0.0', $this->env()['PMS_BIND']);
        $this->assertSame('nas.local', $this->env()['PMS_TLS_DOMAIN']);

        $this->install(['PMS_LAN' => 'no']);
        $env = $this->env();
        $this->assertSame('127.0.0.1', $env['PMS_BIND']);
        $this->assertArrayNotHasKey('PMS_TLS_DOMAIN', $env);
        $this->assertArrayNotHasKey('PMS_TLS_INTERNAL', $env);
        $this->assertSame("{$this->base}/media", $env['PMS_MEDIA_PATH']);
    }

    public function testAMediaFolderWithSpacesSurvives(): void
    {
        [$status, , $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/my films", 'PMS_LAN' => 'no']);

        $this->assertSame(0, $status, $output);
        $this->assertSame("{$this->base}/my films", $this->env()['PMS_MEDIA_PATH']);
        $this->assertStringContainsString("PMS_MEDIA_PATH=\"{$this->base}/my films\"\n", (string) file_get_contents("{$this->base}/home/pms/.env"));
    }

    public function testWithoutATerminalAndWithoutAMediaFolderItStopsAndWritesNothing(): void
    {
        [$status, $calls, $output] = $this->install([]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('PMS_MEDIA_PATH=', $output);
        $this->assertFileDoesNotExist("{$this->base}/home/pms/.env");
        $this->assertStringNotContainsString('compose up', $calls);
    }

    public function testAMediaFolderThatDoesNotExistIsRefused(): void
    {
        [$status, , $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/nowhere", 'PMS_LAN' => 'no']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('There is no folder at', $output);
        $this->assertFileDoesNotExist("{$this->base}/home/pms/.env");
    }

    public function testAnotherInstallationOnThisComputerIsNotTouched(): void
    {
        file_put_contents("{$this->base}/ls.json", '[{"Name":"other","Status":"running(1)","ConfigFiles":"/srv/other/compose.yaml"},{"Name":"pms-server","Status":"running(1)","ConfigFiles":"/srv/source/compose.prod.yaml"}]');

        [$status, $calls, $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('/srv/source', $output);
        $this->assertFileDoesNotExist("{$this->base}/home/pms/.env");
        $this->assertStringNotContainsString('compose up', $calls);
        $this->assertStringNotContainsString('compose pull', $calls);
    }

    public function testItsOwnRunningInstallationIsUpdated(): void
    {
        $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);
        file_put_contents("{$this->base}/ls.json", '[{"Name":"pms-server","Status":"running(1)","ConfigFiles":"' . $this->base . '/home/pms/compose.yaml"}]');

        [$status, , $output] = $this->install([]);

        $this->assertSame(0, $status, $output);
    }

    public function testAReleaseOlderThanTheMinimumIsRefused(): void
    {
        // The same script with the minimum a later release will set.
        $script = "{$this->base}/install.sh";
        file_put_contents($script, preg_replace('/^MIN_VERSION=.*$/m', 'MIN_VERSION=0.6.0', (string) file_get_contents(ROOTPATH . 'site/install.sh'), 1, $count));
        $this->assertSame(1, $count);

        [$status, $calls, $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no', 'PMS_VERSION' => '0.5.9'], $script);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('0.6.0', $output);
        $this->assertStringNotContainsString('compose up', $calls);
    }

    public function testAnEmptyComposeDownloadReplacesNothing(): void
    {
        $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);
        $compose = (string) file_get_contents("{$this->base}/home/pms/compose.yaml");
        file_put_contents("{$this->base}/compose.txt", "<html>not found</html>\n");
        file_put_contents("{$this->base}/calls.txt", '');

        [$status, $calls] = $this->install([]);

        $this->assertSame(1, $status);
        $this->assertSame($compose, (string) file_get_contents("{$this->base}/home/pms/compose.yaml"));
        $this->assertStringNotContainsString('compose up', $calls);
    }

    public function testAFailedStartPrintsTheLogAndFails(): void
    {
        [$status, , $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no', 'FAKE_UP_FAIL' => '1']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('the container said why', $output);
        $this->assertStringNotContainsString('is running', $output);
    }

    public function testADryRunWritesAndStartsNothing(): void
    {
        [$status, $calls, $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/my films", 'PMS_LAN' => 'no', 'PMS_DRY_RUN' => '1']);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString("PMS_MEDIA_PATH=\"{$this->base}/my films\"", $output);
        $this->assertStringContainsString('would run: docker compose pull', $output);
        $this->assertStringContainsString('would run: docker compose up -d --wait', $output);
        $this->assertDirectoryDoesNotExist("{$this->base}/home/pms");
        $this->assertStringNotContainsString('compose pull', $calls);
    }

    public function testAnUpdateKeepsTheLinesItDoesNotOwnExactlyAsTheyWere(): void
    {
        $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);
        $own = "# my notes\n\nPMS_MEDIA_PATH_2='/srv/more films'\nPMS_BACKUP_PATH=D:\\Backups\npms_extra=\"a & b | c\"\n";
        file_put_contents("{$this->base}/home/pms/.env", $own, FILE_APPEND);

        [$status, , $output] = $this->install([]);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString($own, (string) file_get_contents("{$this->base}/home/pms/.env"));
    }

    public function testASingleQuotedMediaFolderWrittenByHandIsRead(): void
    {
        mkdir("{$this->base}/home/pms", 0700, true);
        file_put_contents("{$this->base}/home/pms/.env", "PMS_MEDIA_PATH='{$this->base}/my films'\nPMS_BIND=127.0.0.1\n");

        [$status, , $output] = $this->install([]);

        $this->assertSame(0, $status, $output);
        $this->assertSame("{$this->base}/my films", $this->env()['PMS_MEDIA_PATH']);
    }

    public function testARelativeFolderWorksLikeAnAbsoluteOne(): void
    {
        [$status, , $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no', 'PMS_DIR' => 'here/pms'], null, $this->base);

        $this->assertSame(0, $status, $output);
        $this->assertFileExists("{$this->base}/here/pms/.env");
        $this->assertMatchesRegularExpression('~Open:            http://localhost:\d+/setup#code=~', $output);
        $this->assertStringContainsString('Reachable from:  this computer only', $output);
        $this->assertStringContainsString("Folder:          {$this->base}/here/pms", $output);
    }

    public function testAReleaseWhoseImageCannotBePulledChangesNothing(): void
    {
        $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'PMS_LAN' => 'no']);
        $env     = (string) file_get_contents("{$this->base}/home/pms/.env");
        $compose = (string) file_get_contents("{$this->base}/home/pms/compose.yaml");
        file_put_contents("{$this->base}/releases.json", '[{"tag_name": "v9.9.10"}]');
        file_put_contents("{$this->base}/compose.txt", $compose . "# of the newer release\n");
        file_put_contents("{$this->base}/calls.txt", '');

        [$status, $calls, $output] = $this->install(['FAKE_PULL_FAIL' => '1']);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('9.9.10', $output);
        $this->assertSame($env, (string) file_get_contents("{$this->base}/home/pms/.env"));
        $this->assertSame($compose, (string) file_get_contents("{$this->base}/home/pms/compose.yaml"));
        $this->assertStringNotContainsString('up -d --wait', $calls);
        $this->assertSame([], glob("{$this->base}/home/pms/{.env,compose.yaml}.new", GLOB_BRACE));
    }

    public function testOverSshWithoutATerminalTheNetworkIsNotLetInUnasked(): void
    {
        [$status, , $output] = $this->install(['PMS_MEDIA_PATH' => "{$this->base}/media", 'SSH_CONNECTION' => '203.0.113.5 50000 192.168.1.10 22']);

        $this->assertSame(0, $status, $output);
        $this->assertSame('127.0.0.1', $this->env()['PMS_BIND']);
        $this->assertArrayNotHasKey('PMS_TLS_DOMAIN', $this->env());
        // How to reach it all the same, and how to let the network in.
        $this->assertStringContainsString('ssh -L', $output);
        $this->assertStringContainsString('PMS_LAN=yes', $output);
    }

    public function testTheScriptIsOneFunctionCalledOnItsLastLine(): void
    {
        $lines = array_values(array_filter(array_map(rtrim(...), file(ROOTPATH . 'site/install.sh') ?: [])));

        // A download cut off half-way must run nothing.
        $this->assertSame('main "$@"', end($lines));
        exec('bash -n ' . escapeshellarg(ROOTPATH . 'site/install.sh') . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{int, string, string} exit status, the calls of docker and curl, the output
     */
    private function install(array $environment, ?string $script = null, ?string $workingDirectory = null): array
    {
        // No terminal at all: stdin is not one, and setsid takes the controlling terminal away.
        // Errors are read with the output.
        $process = proc_open(['sh', '-c', 'exec setsid -w bash "$0" 2>&1', $script ?? ROOTPATH . 'site/install.sh'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes, $workingDirectory, $environment + [
            'PATH'          => "{$this->base}/bin:/usr/local/bin:/usr/bin:/bin",
            'HOME'          => "{$this->base}/home",
            'FAKE_LOG'      => "{$this->base}/calls.txt",
            'FAKE_LS'       => "{$this->base}/ls.json",
            'FAKE_RELEASES' => "{$this->base}/releases.json",
            'FAKE_COMPOSE'  => "{$this->base}/compose.txt",
        ]);
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), (string) file_get_contents("{$this->base}/calls.txt"), $output];
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        $values = [];

        foreach (file("{$this->base}/home/pms/.env", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (! str_contains($line, '=') || str_starts_with($line, '#')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $values[$name]  = trim($value, '"\'');
        }

        return $values;
    }
}
