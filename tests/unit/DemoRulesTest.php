<?php

declare(strict_types=1);

namespace Tests\unit;

use App\Support\DemoRules;
use CodeIgniter\Test\CIUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which requests the public demo refuses.
 *
 * @internal
 */
final class DemoRulesTest extends CIUnitTestCase
{
    #[DataProvider('allowed')]
    public function testAllows(string $method, string $path, array $query = []): void
    {
        $this->assertFalse(DemoRules::refuses($method, $path, $query));
    }

    #[DataProvider('refused')]
    public function testRefuses(string $method, string $path, array $query = []): void
    {
        $this->assertTrue(DemoRules::refuses($method, $path, $query));
    }

    public static function allowed(): iterable
    {
        yield from self::named([
            ['GET', 'movies'], ['HEAD', 'stream/abc/file'], ['OPTIONS', 'api/v1/devices'],
            ['POST', 'login/password'], ['POST', 'logout'], ['POST', 'api/v1/playback'],
            ['POST', 'api/v1/playback/abc/seek'], ['DELETE', 'api/v1/playback/abc'], ['POST', 'stream/abc/progress'],
            ['GET', 'admin/titles/5/match'],
            ['GET', 'admin/titles/5/match', ['q' => '']],
            ['post', '/index.php/Login/Password/'],
            ['POST', 'api/v1/devices/pair'], ['POST', 'api/v1/devices/pair/token'], ['POST', 'pair'],
            ['POST', 'api/v1/auth/logout'], ['DELETE', 'api/v1/devices/7'],
            ['POST', 'api/v1/auth/password'], ['POST', 'api/v1/auth/refresh'],
        ]);
    }

    public static function refused(): iterable
    {
        yield from self::named([
            ['POST', 'login'], ['POST', 'login/two-factor'], ['POST', 'libraries/scan-all'], ['PATCH', 'api/v1/me'],
            ['POST', 'api/v1/devices'], ['POST', 'setup'], ['PUT', 'api/v1/parties/x'],
            ['DELETE', 'api/v1/sessions/1'], ['POST', 'LOGOUT/x'], ['DELETE', 'logout'], ['PROPFIND', 'movies'],
            // Only the television routes as they are, and one segment for the device.
            ['DELETE', 'api/v1/devices'], ['DELETE', 'api/v1/devices/7/x'], ['POST', 'api/v1/devices/7'],
            ['PATCH', 'api/v1/devices/7'], ['POST', 'api/v1/devices/pair/token/x'], ['DELETE', 'pair'],
            ['POST', 'api/v1/auth/logout/x'], ['POST', 'api/v1/auth/password/x'], ['POST', 'api/v1/auth/refresh/x'],
            ['POST', 'api/v1/auth/code/start'], ['POST', 'api/v1/auth/code/verify'], ['POST', 'api/v1/auth/two-factor'],
            ['POST', 'api/v1/auth/native/start'], ['POST', 'api/v1/auth/native/token'], ['POST', 'account/devices/7/delete'],
            ['DELETE', 'api/v1/devices/99999999999999999999'], ['DELETE', 'api/v1/devices/abc'],
            ['GET', 'admin/titles/5/match', ['q' => 'x']], ['GET', 'api/v1/admin/titles/5/search'],
            ['GET', 'remote'], ['GET', 'party/ABCDEF'],
            ['GET', 'libraries/new'], ['GET', 'libraries/3/folders/new'], ['GET', 'api/v1/libraries/browse'],
            ['GET', 'admin/server'], ['GET', 'admin/health'], ['GET', 'admin/storage'], ['GET', 'admin/streams'],
            ['GET', 'admin/jobs'], ['GET', 'admin/jobs/status'], ['GET', 'admin/import/1/not-found'],
            ['GET', 'admin/playback-check/1'], ['GET', 'api/v1/sessions'], ['GET', 'api/v1/devices'],
            ['GET', 'api/v1/admin/jobs'], ['GET', 'api/v1/admin/scans'], ['GET', 'api/v1/admin/activity'],
            ['GET', 'api/v1/admin/health'], ['GET', 'api/v1/admin/playback-sessions'], ['GET', 'api/v1/admin/overview'],
            ['get', '/Admin/Server/'], ['GET', 'index.php/admin/server'],
            ['HEAD', 'admin/server'],
            // The router decodes the path and trims spaces before it looks for a route.
            ['GET', 'admin/%73erver'], ['GET', 'admin/server%20'], ['GET', 'admin/server%2F'],
            // A control character in the decoded path is never a real address.
            ['GET', 'admin/server%0A'], ['GET', 'movies%00'], ['POST', 'logout%7F'],
        ]);
    }

    /** @param list<array{0: string, 1: string, 2?: array<string, string>}> $cases */
    private static function named(array $cases): iterable
    {
        foreach ($cases as $case) {
            yield $case[0] . ' ' . $case[1] . (isset($case[2]) ? ' ?' . http_build_query($case[2]) : '') => $case;
        }
    }
}
