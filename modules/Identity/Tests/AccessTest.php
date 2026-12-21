<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Security\Exceptions\SecurityException;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * Deny by default, roles and CSRF.
 *
 * @internal
 */
final class AccessTest extends IdentityTestCase
{
    private const PUBLIC_ROUTES = [
        'GET ping', 'GET login', 'POST login', 'GET setup', 'POST setup', 'POST api/v1/auth/login',
        'POST api/v1/devices', 'POST api/v1/devices/pair', 'POST api/v1/devices/pair/token',
        'GET api/v1/server',
        // Contract revision 2: invitations, email code and administrator sign-in, native authorization.
        'GET api/v1/invitations/1', 'POST api/v1/auth/code/start', 'POST api/v1/auth/code/resend', 'POST api/v1/auth/code/verify',
        'POST api/v1/auth/password', 'POST api/v1/auth/refresh', 'POST api/v1/auth/native/start', 'POST api/v1/auth/native/token',
        'GET login/code', 'POST login/code', 'POST login/resend', 'GET login/password', 'POST login/password',
        // The second step of a sign-in with two-factor (ACC-03): its challenge is the credential.
        'GET login/two-factor', 'POST login/two-factor', 'POST api/v1/auth/two-factor',
        'GET invite/1', 'POST invite/1', 'GET recover/1', 'POST recover/1',
        // The address is its own credential: a signature.
        'GET artwork/1',
    ];

    public function testEveryRegisteredRouteRefusesAnonymousVisitors(): void
    {
        $collection = service('routes')->loadRoutes();
        $routes     = [];

        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            foreach (array_keys($collection->getRoutes($verb, false)) as $pattern) {
                $path = str_replace(['([0-9]+)', '([^/]+)'], '1', (string) $pattern);

                // Streaming addresses carry their own credential: a grant token.
                if (! in_array("{$verb} {$path}", self::PUBLIC_ROUTES, true) && ! str_starts_with($path, 'stream/')) {
                    $routes[] = [$verb, $path];
                }
            }
        }

        $this->assertGreaterThan(15, count($routes));

        foreach ($routes as [$verb, $path]) {
            $this->session = [];
            $response      = $this->send($verb, $path);

            if (str_starts_with($path, 'api/')) {
                $response->assertStatus(401);
            } else {
                $this->assertStringEndsWith('/login', (string) $response->getRedirectUrl(), "{$verb} {$path}");
            }
        }
    }

    public function testANewRouteIsProtectedWithoutAnyConfiguration(): void
    {
        $this->withRoutes([['GET', 'anything/new', static fn (): string => 'secret']]);

        $response = $this->visit('anything/new');

        $this->assertStringEndsWith('/login', (string) $response->getRedirectUrl());
        $response->assertDontSee('secret');
    }

    public function testStreamingRoutesNeedNeitherAccountNorCsrfToken(): void
    {
        $this->withRoutes([['POST', 'stream/(:segment)/progress', static fn (): string => 'reached']]);

        $this->send('POST', 'stream/token/progress')->assertSee('reached');
    }

    public function testThereIsNoRegistrationOrMagicLink(): void
    {
        $routes = service('routes')->loadRoutes();
        $all    = array_keys($routes->getRoutes('GET', false) + $routes->getRoutes('POST', false));

        $this->assertSame([], preg_grep('/register|magic|auth\/a/', $all));
        $this->assertFalse(config('Auth')->allowRegistration);
    }

    public function testAdminRoutesAreForAdministratorsOnly(): void
    {
        $this->withRoutes([['GET', 'api/v1/admin/test', static fn (): string => 'admin area', ['filter' => 'admin']]]);

        $this->actingAs($this->createAccount('member'));
        $refused = $this->visit('api/v1/admin/test');
        $refused->assertStatus(403);
        $this->assertSame('forbidden', $this->json($refused)['code']);

        $this->actingAs($this->createAccount('boss', AccountService::ROLE_ADMIN));
        $this->visit('api/v1/admin/test')->assertSee('admin area');
    }

    public function testDestructiveAdminRoutesNeedARecentPassword(): void
    {
        $this->actingAs($this->createAccount('boss', AccountService::ROLE_ADMIN));
        $this->withRoutes([
            ['GET', 'api/v1/admin/test', static fn (): string => 'done', ['filter' => 'admin:confirmed']],
            ['POST', 'api/v1/auth/confirm', '\Modules\Identity\Controllers\Api\SessionController::confirm'],
        ]);

        $this->assertSame('password_confirmation_required', $this->json($this->visit('api/v1/admin/test'))['code']);

        $this->api('POST', 'api/v1/auth/confirm', ['password' => 'not the password'])->assertStatus(403);
        $this->api('POST', 'api/v1/auth/confirm', ['password' => self::PASSWORD])->assertStatus(204);
        $this->visit('api/v1/admin/test')->assertSee('done');

        $this->travel(config('Identity')->passwordConfirmationSeconds + 1);
        $this->visit('api/v1/admin/test')->assertStatus(403);
    }

    public function testFormsWithoutACsrfTokenAreRejected(): void
    {
        $this->actingAs($this->createAccount('member'));

        $this->expectException(SecurityException::class);

        $this->send('POST', 'account/identity', ['name' => 'Forged']);
    }

    public function testSignInItselfNeedsACsrfToken(): void
    {
        $this->expectException(SecurityException::class);

        $this->send('POST', 'login', ['email' => 'member@example.test']);
    }

    public function testApiRequestsWithoutACsrfTokenGetAProblemDocument(): void
    {
        $this->actingAs($this->createAccount('member'));

        $response = $this->send('PATCH', 'api/v1/me', []);

        $response->assertStatus(403);
        $this->assertSame('csrf_invalid', $this->json($response)['code']);
    }
}
