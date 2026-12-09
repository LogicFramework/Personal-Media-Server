<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * docker/aio/tls-config.sh: what the image writes for plain HTTP and for HTTPS, and that nothing
 * odd from the environment reaches the Caddy or Nginx configuration.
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
        $process = proc_open(
            ['bash', ROOTPATH . 'docker/aio/tls-config.sh'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment + ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'PMS_RUN_DIR' => $this->dir],
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
