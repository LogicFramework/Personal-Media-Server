<?php

declare(strict_types=1);

namespace Modules\Sources\Tests;

use CodeIgniter\Test\CIUnitTestCase;
use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\UrlPolicy;

/**
 * @internal
 */
final class UrlPolicyTest extends CIUnitTestCase
{
    private const HOSTS = ['example.org', 'cdn.example.org'];

    public function testAcceptsAnAddressOfASourceHost(): void
    {
        $target = (new UrlPolicy())->check('HTTPS://Example.ORG/shows/a?page=2', self::HOSTS);

        $this->assertSame(['https', 'example.org', 443, '/shows/a?page=2'], [$target->scheme, $target->host, $target->port, $target->path]);
        $this->assertSame('https://example.org/shows/a?page=2', $target->url());
        $this->assertSame('/shows/a', $target->pathOnly());
        $this->assertSame('/', (new UrlPolicy())->check('http://example.org', self::HOSTS)->path);
        $this->assertSame('example.org', (new UrlPolicy())->check('https://example.org./x', self::HOSTS)->host);
    }

    /**
     * @dataProvider refused
     */
    public function testRefusesEverythingElse(string $url): void
    {
        try {
            (new UrlPolicy())->check($url, self::HOSTS);
            $this->fail("Accepted {$url}");
        } catch (FetchException $e) {
            $this->assertSame(FetchException::URL_REFUSED, $e->reason);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        foreach (
            [
            'other host' => 'https://evil.test/', 'subdomain not listed' => 'https://www.example.org/', 'suffix trick' => 'https://example.org.evil.test/',
            'credentials' => 'https://user:pw@example.org/', 'user only' => 'https://user@example.org/', 'ftp' => 'ftp://example.org/', 'file' => 'file:///etc/passwd',
            'gopher' => 'gopher://example.org/', 'javascript' => 'javascript:alert(1)', 'port' => 'https://example.org:8443/', 'port 22' => 'http://example.org:22/',
            'ip literal' => 'http://127.0.0.1/', 'ip literal v6' => 'http://[::1]/', 'decimal ip' => 'http://2130706433/', 'no host' => 'https:///path',
            'relative' => '/shows', 'empty' => '', 'backslash' => 'https://example.org\\@evil.test/', 'space' => 'https://example.org/a b', 'newline' => "https://example.org/a\r\nHost: evil.test",
            'userinfo trick' => 'https://example.org@evil.test/', 'too long' => 'https://example.org/' . str_repeat('a', 3000),
            ] as $name => $url
        ) {
            yield $name => [$url];
        }
    }

    public function testAnAddedPortIsAllowedForThatSourceOnly(): void
    {
        $this->assertSame(8443, (new UrlPolicy())->check('https://example.org:8443/', self::HOSTS, [8443])->port);

        $this->expectException(FetchException::class);
        (new UrlPolicy())->check('https://example.org:9000/', self::HOSTS, [8443]);
    }
}
