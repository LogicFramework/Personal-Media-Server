<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Admin\Services\Reachability;

/**
 * Who can reach this server, and the public certificate of its own authority.
 *
 * @internal
 */
final class ReachabilityTest extends CIUnitTestCase
{
    private const PEM = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n";

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = sys_get_temp_dir() . '/pms-root-' . bin2hex(random_bytes(6)) . '.crt';
        file_put_contents($this->file, self::PEM);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);

        parent::tearDown();
    }

    public function testTheModeFollowsTheAddressAndTheAuthority(): void
    {
        $this->assertSame('local', (new Reachability('http://localhost:7890/', false, $this->file))->mode());
        $this->assertSame('local', (new Reachability('http://127.0.0.1:7890/', false, $this->file))->mode());
        $this->assertSame('own-authority', (new Reachability('https://192.168.1.10:8443/', true, $this->file))->mode());
        $this->assertSame('public', (new Reachability('https://pms.example.com/', false, $this->file))->mode());
    }

    public function testTheCertificateIsGivenOnlyWithTheOwnAuthority(): void
    {
        $this->assertSame(self::PEM, (new Reachability('https://192.168.1.10/', true, $this->file))->rootCertificate());
        $this->assertNull((new Reachability('http://localhost:7890/', false, $this->file))->rootCertificate());
        $this->assertNull((new Reachability('https://pms.example.com/', false, $this->file))->rootCertificate());
    }

    public function testAMissingFileOrSomethingElseThanACertificateIsNothing(): void
    {
        $this->assertNull((new Reachability('https://192.168.1.10/', true, $this->file . '.missing'))->rootCertificate());

        // Never a private key, whatever the path points at.
        file_put_contents($this->file, "-----BEGIN EC PRIVATE KEY-----\nMHc\n-----END EC PRIVATE KEY-----\n");
        $this->assertNull((new Reachability('https://192.168.1.10/', true, $this->file))->rootCertificate());
    }

    public function testTheAddressIsKeptForThePage(): void
    {
        $this->assertSame('https://192.168.1.10:8443/', (new Reachability('https://192.168.1.10:8443/', true, $this->file))->address());
    }
}
