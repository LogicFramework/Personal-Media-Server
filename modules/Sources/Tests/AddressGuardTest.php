<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Sources\Fetch\AddressGuard;

/**
 * @internal
 */
final class AddressGuardTest extends CIUnitTestCase
{
    /**
     * @dataProvider refused
     */
    public function testRefusesAddressesThatAreNotPublic(string $address): void
    {
        $this->assertFalse((new AddressGuard())->isPublic($address), $address);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        foreach (
            [
            'this network' => '0.0.0.1', 'private 10' => '10.1.2.3', 'private 172' => '172.20.0.1', 'private 192' => '192.168.1.5',
            'loopback' => '127.0.0.1', 'loopback high' => '127.255.255.254', 'link-local' => '169.254.1.1', 'cloud metadata' => '169.254.169.254',
            'carrier-grade NAT' => '100.64.0.1', 'alibaba metadata' => '100.100.100.200', 'multicast' => '224.0.0.1', 'reserved' => '240.0.0.1',
            'broadcast' => '255.255.255.255', 'documentation' => '203.0.113.9', 'benchmark' => '198.19.0.1', 'protocol assignments' => '192.0.0.8',
            'v6 loopback' => '::1', 'v6 unspecified' => '::', 'v6 unique local' => 'fd00:ec2::254', 'v6 link-local' => 'fe80::1',
            'v6 multicast' => 'ff02::1', 'v6 documentation' => '2001:db8::1', 'v6 Teredo' => '2001::1', '6to4' => '2002:c0a8:101::1',
            'mapped loopback' => '::ffff:127.0.0.1', 'mapped private' => '::ffff:10.0.0.1', 'mapped metadata' => '::ffff:a9fe:a9fe',
            'NAT64' => '64:ff9b::7f00:1', 'not an address' => 'example.com', 'empty' => '', 'octal looking' => '0177.0.0.1',
            ] as $name => $address
        ) {
            yield $name => [$address];
        }
    }

    /**
     * @dataProvider accepted
     */
    public function testAcceptsPublicAddresses(string $address): void
    {
        $this->assertTrue((new AddressGuard())->isPublic($address), $address);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accepted(): iterable
    {
        foreach (['1.1.1.1' => '1.1.1.1', 'google dns' => '8.8.8.8', 'edge of 172.16/12' => '172.32.0.1', 'edge of 100.64/10' => '100.128.0.1', 'v6 global' => '2606:4700:4700::1111', 'mapped public' => '::ffff:8.8.8.8'] as $name => $address) {
            yield $name => [$address];
        }
    }
}
