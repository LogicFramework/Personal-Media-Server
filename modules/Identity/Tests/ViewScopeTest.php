<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Filters\ViewScope;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Tests\Support\DeviceTestCase;
use Modules\Identity\Tests\Support\ListsApiRoutes;

/**
 * What a view device (televisions, paired devices) may do
 * (docs/superpowers/specs/2026-12-10-client-api-design.md, section 5).
 *
 * @internal
 */
final class ViewScopeTest extends DeviceTestCase
{
    use ListsApiRoutes;

    /** Method and route; {id} stands for the route's placeholder. */
    private const ALLOWED = [
        'GET api/v1/me',
        'POST api/v1/auth/logout',
        'GET api/v1/devices',
        'DELETE api/v1/devices/{id}',
        'GET api/v1/continue-watching',
        'GET api/v1/history',
        'GET api/v1/favorites',
        'GET api/v1/watchlist',
        'GET api/v1/libraries',
        'GET api/v1/titles',
        'GET api/v1/genres',
        'GET api/v1/years',
        'GET api/v1/titles/{id}',
        'GET api/v1/titles/{id}/children',
        'GET api/v1/titles/{id}/state',
        'GET api/v1/titles/{id}/next',
        'GET api/v1/home',
        'GET api/v1/search',
        'GET api/v1/collections',
        'GET api/v1/collections/{id}',
        'GET api/v1/people/{id}',
        'GET api/v1/lists',
        'GET api/v1/lists/{id}',
        'GET api/v1/notifications',
        'POST api/v1/notifications/read',
        'DELETE api/v1/titles/{id}/continue',
        'PUT api/v1/titles/{id}/watched',
        'DELETE api/v1/titles/{id}/watched',
        'PUT api/v1/titles/{id}/favorite',
        'DELETE api/v1/titles/{id}/favorite',
        'PUT api/v1/titles/{id}/watchlist',
        'DELETE api/v1/titles/{id}/watchlist',
        'POST api/v1/playback',
        'GET api/v1/playback/{id}',
        'DELETE api/v1/playback/{id}',
        'POST api/v1/playback/{id}/seek',
        'GET api/v1/files/{id}/subtitle-search',
        'POST api/v1/files/{id}/subtitle-search',
        'POST api/v1/files/{id}/subtitle-downloads',
        'GET api/v1/subtitle-downloads/{id}',
    ];

    private const REFUSED = [
        // A television reads lists; changing them is for a full sign-in.
        'POST api/v1/lists',
        'PATCH api/v1/lists/{id}',
        'DELETE api/v1/lists/{id}',
        'PUT api/v1/lists/{id}/items/{id}',
        'DELETE api/v1/lists/{id}/items/{id}',
        'PUT api/v1/lists/{id}/order',
        // A phone of a full sign-in controls a player; a television token only watches.
        'GET api/v1/remote/players',
        'POST api/v1/remote/players',
        'PUT api/v1/remote/players/{id}',
        'DELETE api/v1/remote/players/{id}',
        'POST api/v1/remote/players/{id}/commands',
        'POST api/v1/auth/confirm',
        // Contract revision 2: a television watches; it does not edit the identity or manage sign-ins.
        'PATCH api/v1/me',
        // Watching together is for the web player; a television plays through its own session.
        'POST api/v1/parties',
        'GET api/v1/parties/{id}',
        'PUT api/v1/parties/{id}',
        'DELETE api/v1/parties/{id}',
        'GET api/v1/me/permissions',
        'GET api/v1/sessions',
        'POST api/v1/sessions/revoke-others',
        'DELETE api/v1/sessions/{id}',
        'GET api/v1/admin/overview',
        'GET api/v1/admin/users',
        'GET api/v1/admin/users/{id}',
        'PUT api/v1/admin/users/{id}/role',
        'PUT api/v1/admin/users/{id}/password',
        'POST api/v1/admin/users/{id}/disable',
        'POST api/v1/admin/users/{id}/enable',
        'DELETE api/v1/admin/users/{id}',
        'DELETE api/v1/admin/users/{id}/devices/{id}',
        'GET api/v1/admin/jobs',
        'GET api/v1/admin/scans',
        'GET api/v1/admin/activity',
        'POST api/v1/admin/jobs/{id}/retry',
        'POST api/v1/admin/jobs/{id}/cancel',
        'GET api/v1/admin/playback-sessions',
        'DELETE api/v1/admin/playback-sessions/{id}',
        'GET api/v1/admin/settings',
        'PATCH api/v1/admin/settings',
        'PUT api/v1/admin/settings/cast',
        'PUT api/v1/admin/settings/transcoding',
        'POST api/v1/admin/settings/reset',
        'GET api/v1/admin/health',
        'POST api/v1/admin/health',
        'GET api/v1/libraries/manage',
        'POST api/v1/libraries',
        'GET api/v1/libraries/{id}',
        'PATCH api/v1/libraries/{id}',
        'POST api/v1/libraries/{id}/scan',
        'PUT api/v1/libraries/{id}/kind',
        'PUT api/v1/libraries/{id}/sharing',
        'POST api/v1/libraries/{id}/purge-missing',
        'DELETE api/v1/libraries/{id}',
        'GET api/v1/libraries/browse',
        'POST api/v1/libraries/{id}/folders',
        'DELETE api/v1/libraries/{id}/folders/{id}',
        'GET api/v1/admin/folders',
        'POST api/v1/admin/folders',
        'DELETE api/v1/admin/folders/{id}',
        'GET api/v1/admin/files',
        'GET api/v1/admin/files/{id}',
        'POST api/v1/admin/files/{id}/movie',
        'POST api/v1/admin/files/{id}/episodes',
        'POST api/v1/admin/files/{id}/ignore',
        'POST api/v1/admin/files/{id}/recognize',
        'GET api/v1/admin/review',
        'GET api/v1/admin/titles',
        'GET api/v1/admin/titles/{id}/match',
        'GET api/v1/admin/titles/{id}/search',
        'POST api/v1/admin/titles/{id}/match',
        'POST api/v1/admin/titles/{id}/merge',
        'POST api/v1/admin/titles/{id}/no-record',
        'POST api/v1/admin/titles/{id}/automatic',
        'PATCH api/v1/admin/titles/{id}',
        'POST api/v1/admin/titles/{id}/refresh',
        'POST api/v1/libraries/titles/{id}/scan',
    ];

    /** A token is not looked at here, whatever its scope. */
    private const ANONYMOUS = [
        'POST api/v1/auth/login',
        'POST api/v1/devices',
        'POST api/v1/devices/pair',
        'POST api/v1/devices/pair/token',
        'GET api/v1/server',
        'GET api/v1/invitations/{id}',
        'POST api/v1/auth/code/start',
        'POST api/v1/auth/code/resend',
        'POST api/v1/auth/code/verify',
        'POST api/v1/auth/password',
        'POST api/v1/auth/two-factor',
        'POST api/v1/auth/refresh',
        'POST api/v1/auth/native/start',
        'POST api/v1/auth/native/token',
        // Sonarr, Radarr or a script with the integration key (ADM-08).
        'POST api/v1/integrations/scan',
        // The CORS preflight of any API address.
        'OPTIONS api/(.*)',
    ];

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ana = $this->createAccount('ana');
    }

    public function testViewDeviceIsRefusedWhatIsNotListed(): void
    {
        $token = $this->television()->token;

        $this->assertProblem(
            $this->bearer($token, 'POST', 'api/v1/auth/confirm', ['password' => self::PASSWORD]),
            403,
            'forbidden',
        );
        $this->assertProblem($this->bearer($token, 'PATCH', 'api/v1/me', ['name' => 'Renamed']), 403, 'forbidden');
        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/sessions'), 403, 'forbidden');
        // A trailing slash reaches the same route, and the same refusal.
        $this->assertProblem($this->bearer($token, 'PATCH', 'api/v1/me/', ['name' => 'Renamed']), 403, 'forbidden');

        $this->assertNotSame('Renamed', service('activeProfile')->current($this->ana)->name);
    }

    public function testEveryRegisteredApiRouteIsDecided(): void
    {
        $registered = $this->apiRoutes();
        $decided    = [...self::ALLOWED, ...self::REFUSED, ...self::ANONYMOUS];
        sort($decided);

        // A new route fails here until someone decides whether a television may use it.
        $this->assertSame($decided, $registered);

        $token = $this->television()->token;

        foreach (self::ALLOWED as $route) {
            [$method, $path] = explode(' ', str_replace('{id}', '7', $route));
            $this->assertTrue(ViewScope::allows($method, $path), $route);
        }

        foreach (self::REFUSED as $route) {
            [$method, $path] = explode(' ', str_replace('{id}', '7', $route));
            $this->assertFalse(ViewScope::allows($method, $path), $route);
            $this->assertProblem($this->bearer($token, $method, $path), 403, 'forbidden');
        }
    }

    public function testViewScopeMatchesExactRoutesOnly(): void
    {
        $this->assertTrue(ViewScope::allows('GET', 'api/v1/playback/0f8a2c1e-1111-4222-8333-444455556666'));

        foreach (
            [
            ['get', 'api/v1/me'],
            ['HEAD', 'api/v1/me'],
            ['POST', 'api/v1/me'],
            ['GET', 'api/v1/ME'],
            ['GET', 'API/v1/me'],
            ['GET', 'api/v1/me/'],
            ['GET', '/api/v1/me'],
            ['GET', "api/v1/me\n"],
            ['GET', 'api/v1/me/extra'],
            ['GET', 'x/api/v1/me'],
            ['DELETE', 'api/v1/devices'],
            ['DELETE', 'api/v1/devices/7/8'],
            ['PATCH', 'api/v1/me/7x'],
            ['GET', 'api/v1/profiles'],
            ['GET', 'api/v1/playback/a%2Fseek'],
            ['GET', 'api/v1/playback/..'],
            ] as [$method, $path]
        ) {
            $this->assertFalse(ViewScope::allows($method, $path), $method . ' ' . $path);
        }
    }

    public function testViewDeviceRemovesOnlyItself(): void
    {
        $phone = $this->issue($this->ana);
        $tv    = $this->television();

        $this->assertProblem(
            $this->bearer($tv->token, 'DELETE', 'api/v1/devices/' . $phone->device->id),
            403,
            'forbidden',
        );
        $this->bearer($phone->token, 'GET', 'api/v1/me')->assertStatus(200);

        $this->bearer($tv->token, 'DELETE', 'api/v1/devices/' . $tv->device->id)->assertStatus(204);
        $this->assertProblem($this->bearer($tv->token, 'GET', 'api/v1/me'), 401, 'unauthenticated');
    }

    public function testFullDeviceKeepsItsRights(): void
    {
        $phone = $this->issue($this->ana);
        $tv    = $this->television();

        $this->bearer($phone->token, 'PATCH', 'api/v1/me', ['name' => 'Ana B'])->assertStatus(200);
        $this->bearer($phone->token, 'GET', 'api/v1/sessions')->assertStatus(200);
        $this->bearer($phone->token, 'DELETE', 'api/v1/devices/' . $tv->device->id)->assertStatus(204);
    }

    private function television(): IssuedDevice
    {
        $issued = $this->issue($this->ana, 'webos', 'Living room');
        $this->assertTrue($issued->device->isView());

        return $issued;
    }
}
