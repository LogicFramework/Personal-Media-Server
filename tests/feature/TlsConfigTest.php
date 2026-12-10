<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * The scripts of the all-in-one image (docker/aio): what is written for plain HTTP, HTTPS and the
 * media folders, that nothing odd from the environment reaches the Caddy or Nginx configuration,
 * what the health check notices, and that an upgrade is preceded by a backup.
 *
 * @internal
 */
final class TlsConfigTest extends CIUnitTestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('The script needs a Linux shell.');
        }

        $this->dir = sys_get_temp_dir() . '/pms-tls-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/bin/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->dir . '/bin')) {
            rmdir($this->dir . '/bin');
        }

        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }

        parent::tearDown();
    }

    public function testWithoutADomainNginxServesPlainHttpOnPort80AndThereIsNoCaddyfile(): void
    {
        [$status] = $this->configure([]);

        $this->assertSame(0, $status);
        $this->assertSame("listen 80 default_server;\n", file_get_contents("{$this->dir}/nginx-listen.conf"));
        $this->assertSame("80\n", file_get_contents("{$this->dir}/nginx.port"));
        $this->assertFileDoesNotExist("{$this->dir}/Caddyfile");
    }

    public function testADomainPutsCaddyInFrontAndKeepsPlainHttp(): void
    {
        [$status, $output] = $this->configure(['PMS_TLS_DOMAIN' => 'pms.example.com', 'PMS_TLS_EMAIL' => 'admin@example.com']);

        $this->assertSame(0, $status, $output);
        $caddy = (string) file_get_contents("{$this->dir}/Caddyfile");
        $this->assertStringContainsString("pms.example.com {\n", $caddy);
        $this->assertStringContainsString("\temail admin@example.com", $caddy);
        $this->assertStringContainsString("\tadmin off", $caddy);
        $this->assertStringContainsString('auto_https disable_redirects', $caddy);
        $this->assertStringContainsString(":80 {\n\treverse_proxy 127.0.0.1:8081", $caddy);
        $this->assertStringNotContainsString('tls ', $caddy);
        $listen = (string) file_get_contents("{$this->dir}/nginx-listen.conf");
        $this->assertStringContainsString('listen 127.0.0.1:8081 default_server;', $listen);
        $this->assertStringContainsString('set_real_ip_from 127.0.0.1;', $listen);
        $this->assertSame("8081\n", file_get_contents("{$this->dir}/nginx.port"));
    }

    public function testOwnCertificateFilesReplaceLetsEncrypt(): void
    {
        mkdir($this->dir);
        file_put_contents("{$this->dir}/c.pem", 'x');
        file_put_contents("{$this->dir}/k.pem", 'x');

        [$status, $output] = $this->configure([
            'PMS_TLS_DOMAIN' => 'pms.example.com',
            'PMS_TLS_CERT'   => "{$this->dir}/c.pem",
            'PMS_TLS_KEY'    => "{$this->dir}/k.pem",
        ]);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString("tls {$this->dir}/c.pem {$this->dir}/k.pem", (string) file_get_contents("{$this->dir}/Caddyfile"));
        unlink("{$this->dir}/c.pem");
        unlink("{$this->dir}/k.pem");
    }

    public function testTheInternalAuthorityServesAnAddressOrAShortNameWithoutHsts(): void
    {
        foreach (['192.168.1.10', 'nas', 'nas.local'] as $name) {
            [$status, $output] = $this->configure(['PMS_TLS_DOMAIN' => $name, 'PMS_TLS_INTERNAL' => 'true']);

            $this->assertSame(0, $status, $output);
            $caddy = (string) file_get_contents("{$this->dir}/Caddyfile");
            $this->assertStringContainsString("{$name} {\n\ttls internal\n\treverse_proxy 127.0.0.1:8081", $caddy);
            $this->assertStringContainsString("\tdefault_sni {$name}\n", $caddy);
            $this->assertStringContainsString("\tskip_install_trust\n", $caddy);
            $this->assertStringNotContainsString('Strict-Transport-Security', $caddy);
        }
    }

    public function testEveryMediaRootGetsAnInternalLocation(): void
    {
        [$status, $output] = $this->runScript(['bash', ROOTPATH . 'docker/aio/media-config.sh', 'main:/media/main, media2:/media/More Films/']);

        $this->assertSame(0, $status, $output);
        $this->assertSame(
            "location ^~ /_media/main/ {\n    include /etc/nginx/pms/pms-internal.conf;\n    alias \"/media/main/\";\n}\n"
            . "location ^~ /_media/media2/ {\n    include /etc/nginx/pms/pms-internal.conf;\n    alias \"/media/More Films/\";\n}\n",
            file_get_contents("{$this->dir}/nginx-media.conf"),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedMediaRoots(): iterable
    {
        yield 'nothing' => [''];
        yield 'no key' => ['/media/main'];
        yield 'a capital in the key' => ['Main:/media/main'];
        yield 'a repeated key' => ['main:/media/a,main:/media/b'];
        yield 'a relative path' => ['main:media'];
        yield 'the whole system' => ['main:/'];
        yield 'the data volume' => ['main:/data/config'];
        yield 'a way up' => ['main:/media/../data'];
        yield 'a quote' => ['main:/media/a"; autoindex on; "'];
        yield 'a variable' => ['main:/media/$uri'];
    }

    /**
     * @dataProvider refusedMediaRoots
     */
    public function testAMediaRootThatNginxCannotServeSafelyIsRefused(string $roots): void
    {
        [$status, $output] = $this->runScript(['bash', ROOTPATH . 'docker/aio/media-config.sh', $roots]);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('pms-media-config:', $output);
        $this->assertFileDoesNotExist("{$this->dir}/nginx-media.conf");
    }

    public function testTheHealthCheckNoticesAProcessThatIsNotRunning(): void
    {
        $this->fake('curl', 'exit 0');
        $this->fake('supervisorctl', 'echo "$@"');
        file_put_contents("{$this->dir}/nginx.port", "80\n");
        $healthcheck = ['sh', ROOTPATH . 'docker/aio/healthcheck.sh'];

        $this->assertNotSame(0, $this->runScript($healthcheck)[0], 'Not before the migrations.');

        touch("{$this->dir}/ready");
        $this->assertSame(0, $this->runScript($healthcheck)[0]);

        // What supervisorctl does when one of the named programs is not RUNNING.
        $this->fake('supervisorctl', 'for name in "$@"; do echo "$name"; done; exit 3');
        [$status, $output] = $this->runScript($healthcheck);

        $this->assertNotSame(0, $status);

        foreach (['worker', 'worker-interactive', 'streamer', 'scheduler'] as $program) {
            $this->assertStringContainsString("\n{$program}\n", $output);
        }
    }

    /**
     * @return iterable<string, array{string, bool, int, bool}> batches of two migrations, whether the
     *                                                          database exists, exit status of the
     *                                                          backup, whether one is expected
     */
    public static function upgrades(): iterable
    {
        yield 'a new database' => ['--- ---', false, 0, false];
        yield 'nothing applied yet' => ['--- ---', true, 0, false];
        yield 'up to date' => ['1 1', true, 0, false];
        yield 'migrations waiting' => ['1 ---', true, 0, true];
        yield 'the backup fails' => ['1 ---', true, 1, true];
    }

    /**
     * @dataProvider upgrades
     */
    public function testPendingMigrationsAreBackedUpBeforeTheyRun(string $batches, bool $exists, int $backupStatus, bool $expected): void
    {
        $rows = '';

        foreach (explode(' ', $batches) as $batch) {
            $rows .= sprintf("| App | 2026-01-01 | Name | default | --- | %-5s |\n", $batch);
        }

        mkdir($this->dir);
        file_put_contents("{$this->dir}/status", $rows);
        file_put_contents("{$this->dir}/env", "export database_default_database={$this->dir}/pms.db\n");

        if ($exists) {
            file_put_contents("{$this->dir}/pms.db", 'data');
        }

        $this->fake('runuser', "case \"\$*\" in *migrate:status) cat '{$this->dir}/status' ;; *) echo migrate >> '{$this->dir}/calls' ;; esac");
        $this->fake('pms-backup', "echo \"backup keep=\$PMS_BACKUP_KEEP\" >> '{$this->dir}/calls'; exit {$backupStatus}");

        [$status, $output] = $this->runScript(['bash', ROOTPATH . 'docker/aio/bootstrap.sh'], ['PMS_APP_ROOT' => $this->dir]);

        $calls = ($expected ? "backup keep=0\n" : '') . ($backupStatus === 0 ? "migrate\n" : '');
        $this->assertSame($calls, file_get_contents("{$this->dir}/calls"), $output);
        $this->assertSame($backupStatus === 0, $status === 0, $output);
        $this->assertSame($backupStatus === 0, is_file("{$this->dir}/ready"));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedSettings(): iterable
    {
        yield 'an address' => [['PMS_TLS_DOMAIN' => '192.168.1.5']];
        yield 'no dot' => [['PMS_TLS_DOMAIN' => 'localhost']];
        yield 'a brace' => [['PMS_TLS_DOMAIN' => "pms.example.com {\n    respond 200"]];
        yield 'a space' => [['PMS_TLS_DOMAIN' => 'pms.example.com evil.com']];
        yield 'a path' => [['PMS_TLS_DOMAIN' => 'pms.example.com/x']];
        yield 'an odd e-mail' => [['PMS_TLS_DOMAIN' => 'pms.example.com', 'PMS_TLS_EMAIL' => "a@b.co\nadmin on"]];
        yield 'only a certificate' => [['PMS_TLS_DOMAIN' => 'pms.example.com', 'PMS_TLS_CERT' => '/etc/hostname']];
        yield 'a certificate path with a space' => [['PMS_TLS_DOMAIN' => 'pms.example.com', 'PMS_TLS_CERT' => '/a b', 'PMS_TLS_KEY' => '/c']];
        yield 'internal without a name' => [['PMS_TLS_INTERNAL' => 'true']];
        yield 'internal that is neither yes nor no' => [['PMS_TLS_DOMAIN' => '192.168.1.10', 'PMS_TLS_INTERNAL' => 'maybe']];
        yield 'internal with a number too large' => [['PMS_TLS_DOMAIN' => '192.168.1.300', 'PMS_TLS_INTERNAL' => 'true']];
        yield 'internal with a brace' => [['PMS_TLS_DOMAIN' => "nas {\n respond 200", 'PMS_TLS_INTERNAL' => 'true']];
        yield 'internal with own certificate' => [['PMS_TLS_DOMAIN' => 'nas', 'PMS_TLS_INTERNAL' => 'true', 'PMS_TLS_CERT' => '/etc/hostname', 'PMS_TLS_KEY' => '/etc/hostname']];
    }

    /**
     * @dataProvider refusedSettings
     *
     * @param array<string, string> $environment
     */
    public function testBadSettingsAreRefusedAndWriteNoCaddyfile(array $environment): void
    {
        [$status, $output] = $this->configure($environment);

        $this->assertNotSame(0, $status);
        $this->assertStringContainsString('pms-tls-config:', $output);
        $this->assertFileDoesNotExist("{$this->dir}/Caddyfile");
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function configure(array $environment): array
    {
        return $this->runScript(['bash', ROOTPATH . 'docker/aio/tls-config.sh'], $environment);
    }

    /** A stand-in for a program of the image, found before the real one. */
    private function fake(string $program, string $body): void
    {
        if (! is_dir("{$this->dir}/bin")) {
            mkdir("{$this->dir}/bin", 0700, true);
        }

        file_put_contents("{$this->dir}/bin/{$program}", "#!/bin/sh\n{$body}\n");
        chmod("{$this->dir}/bin/{$program}", 0700);
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     *
     * @return array{int, string} exit status and combined output
     */
    private function runScript(array $command, array $environment = []): array
    {
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment + ['PATH' => "{$this->dir}/bin:/usr/local/bin:/usr/bin:/bin", 'PMS_RUN_DIR' => $this->dir],
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
