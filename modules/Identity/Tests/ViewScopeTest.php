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
        'GET api/v1/profiles',
        'PATCH api/v1/profiles/{id}',
        'POST api/v1/profiles/{id}/select',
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
        'POST api/v1/auth/confirm',
        'POST api/v1/profiles',
        'DELETE api/v1/profiles/{id}',
        'GET api/v1/admin/overview',
        'GET api/v1/admin/users',
        'POST api/v1/admin/users',
        'GET api/v1/admin/users/{id}',
        'PUT api/v1/admin/users/{id}/role',
        'PUT api/v1/admin/users/{id}/password',
        'POST api/v1/admin/users/{id}/disable',
        'POST api/v1/admin/users/{id}/enable',
        'DELETE api/v1/admin/users/{id}',
        'DELETE api/v1/admin/users/{id}/devices/{id}',
        'POST api/v1/admin/users/{id}/profiles',
        'PATCH api/v1/admin/users/{id}/profiles/{id}',
        'DELETE api/v1/admin/users/{id}/profiles/{id}/pin',
        'DELETE api/v1/admin/users/{id}/profiles/{id}',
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
        $profile = $this->createProfile($this->ana, 'Ana');
        $token   = $this->television()->token;

        $this->assertProblem(
            $this->bearer($token, 'POST', 'api/v1/auth/confirm', ['password' => self::PASSWORD]),
            403,
            'forbidden',
        );
        $this->assertProblem(
            $this->bearer($token, 'POST', 'api/v1/profiles', ['name' => 'Kids', 'avatar' => 'fox']),
            403,
            'forbidden',
        );
        $this->assertProblem($this->bearer($token, 'DELETE', 'api/v1/profiles/' . $profile->id), 403, 'forbidden');
        // A trailing slash reaches the same route, and the same refusal.
        $this->assertProblem(
            $this->bearer($token, 'POST', 'api/v1/profiles/', ['name' => 'Kids', 'avatar' => 'fox']),
            403,
            'forbidden',
        );

        $this->assertSame(1, db_connect()->table('profiles')->countAllResults());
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
            ['PATCH', 'api/v1/profiles/7x'],
            ['GET', 'api/v1/playback/a%2Fseek'],
            ['GET', 'api/v1/playback/..'],
            ] as [$method, $path]
        ) {
            $this->assertFalse(ViewScope::allows($method, $path), $method . ' ' . $path);
        }
    }

    public function testViewDeviceChangesOnlyPlaybackPreferencesOfTheSelectedProfile(): void
    {
        $mine  = $this->createProfile($this->ana, 'Ana');
        $other = $this->createProfile($this->ana, 'Kids');
        $token = $this->television()->token;
        $path  = 'api/v1/profiles/' . $mine->id;

        // Nothing is selected yet.
        $this->assertProblem($this->bearer($token, 'PATCH', $path, ['autoplay_next' => false]), 403, 'forbidden');

        $this->bearer($token, 'POST', $path . '/select')->assertStatus(200);

        $changed = $this->bearer($token, 'PATCH', $path, ['autoplay_next' => false]);
        $changed->assertStatus(200);
        $this->assertFalse($this->json($changed)['autoplay_next']);

        $this->bearer($token, 'PATCH', $path, [
            'preferred_audio_lang'    => null,
            'preferred_subtitle_lang' => null,
            'subtitle_mode'           => 'forced',
            'view_mode'               => 'list',
        ])->assertStatus(200);

        $refused = [
            ['name' => 'Renamed'],
            ['pin' => '1234'],
            ['avatar' => 'owl'],
            ['locale' => 'ro'],
            ['password' => self::PASSWORD, 'autoplay_next' => true],
            // One field too many refuses the whole change.
            ['autoplay_next' => true, 'name' => 'Renamed'],
        ];

        foreach ($refused as $body) {
            $this->assertProblem($this->bearer($token, 'PATCH', $path, $body), 403, 'forbidden');
        }

        $this->assertProblem(
            $this->bearer($token, 'PATCH', 'api/v1/profiles/' . $other->id, ['autoplay_next' => false]),
            403,
            'forbidden',
        );

        $this->freshServices();
        $mine = service('profiles')->get($this->ana, $mine->id);

        $this->assertSame(['Ana', 'fox', 'en'], [$mine->name, $mine->avatar, $mine->locale]);
        $this->assertFalse($mine->hasPin());
        $this->assertFalse($mine->autoplayNext);
        $this->assertTrue(service('profiles')->get($this->ana, $other->id)->autoplayNext);
    }

    public function testViewDeviceUnlocksWithThePinOnly(): void
    {
        $profile = $this->createProfile($this->ana, 'Ana', '4321');
        $token   = $this->television()->token;
        $path    = 'api/v1/profiles/' . $profile->id;

        $this->assertProblem(
            $this->bearer($token, 'POST', $path . '/select', ['password' => self::PASSWORD]),
            403,
            'forbidden',
        );
        $this->assertNull($this->json($this->bearer($token, 'GET', 'api/v1/me'))['profile']);

        $this->bearer($token, 'POST', $path . '/select', ['pin' => '4321'])->assertStatus(200);

        $this->assertProblem(
            $this->bearer($token, 'PATCH', $path, ['autoplay_next' => false, 'password' => self::PASSWORD]),
            403,
            'forbidden',
        );
        $this->bearer($token, 'PATCH', $path, ['autoplay_next' => false, 'current_pin' => '4321'])->assertStatus(200);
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
        $profile = $this->createProfile($this->ana, 'Ana', '4321');
        $phone   = $this->issue($this->ana);
        $tv      = $this->television();
        $path    = 'api/v1/profiles/' . $profile->id;

        $this->bearer($phone->token, 'POST', $path . '/select', ['password' => self::PASSWORD])->assertStatus(200);
        $this->bearer($phone->token, 'PATCH', $path, ['name' => 'Ana B', 'password' => self::PASSWORD])->assertStatus(200);
        $this->bearer($phone->token, 'DELETE', 'api/v1/devices/' . $tv->device->id)->assertStatus(204);
    }

    private function television(): IssuedDevice
    {
        $issued = $this->issue($this->ana, 'webos', 'Living room');
        $this->assertTrue($issued->device->isView());

        return $issued;
    }
}
