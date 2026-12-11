<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Jobs\HealthCheckJob;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Tests\Support\ListsApiRoutes;
use Modules\Identity\Tests\Support\SignedInApp;

/**
 * Who may call the administration API. Every registered route under it is
 * walked, so that a route added later is covered too.
 *
 * @internal
 */
final class AdminApiAuthorizationTest extends AdminTestCase
{
    use ListsApiRoutes;
    use SignedInApp;

    public function testAnonymousIsRefused(): void
    {
        foreach ($this->adminRoutes() as [$method, $path]) {
            $this->assertProblem($this->anonymous($method, $path), 401, 'unauthenticated');
        }
    }

    public function testViewDevicesAreRefused(): void
    {
        $token = $this->app($this->admin, 'webos');

        foreach ($this->adminRoutes() as [$method, $path]) {
            $this->assertProblem($this->bearer($token, $method, $path), 403, 'forbidden');
        }
    }

    public function testMembersAreRefused(): void
    {
        $token = $this->app($this->ana);

        foreach ($this->adminRoutes() as [$method, $path]) {
            $this->assertProblem($this->bearer($token, $method, $path), 403, 'forbidden');
        }

        $this->assertSame([], $this->audited('settings.changed'));
        $this->assertSame(0, $this->db->table('jobs')->where('type', HealthCheckJob::TYPE)->countAllResults());
        $this->assertCount(3, service('accounts')->all());
    }

    public function testCookieRequestsNeedCsrf(): void
    {
        $this->watchAs($this->admin);
        $changing = array_filter($this->adminRoutes(), static fn (array $route): bool => $route[0] !== 'GET');
        $this->assertNotEmpty($changing);

        foreach ($changing as [$method, $path]) {
            $this->assertProblem($this->api($method, $path, [], ['X-CSRF-TOKEN' => 'wrong']), 403, 'csrf_invalid');
        }
    }

    public function testAnAdministratorNeedsASelectedProfile(): void
    {
        $token = service('devices')->create($this->admin, 'Phone', 'android', false, '10.0.0.7')->token;
        $this->freshServices();

        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/admin/overview'), 403, 'profile_required');
    }

    /** @return list<array{string, string}> method and path, placeholders filled with 1 */
    private function adminRoutes(): array
    {
        $routes = [];

        foreach ($this->apiRoutes() as $route) {
            [$method, $path] = explode(' ', $route);

            if (str_starts_with($path, 'api/v1/admin/')) {
                $routes[] = [$method, str_replace('{id}', '1', $path)];
            }
        }

        $this->assertGreaterThan(8, count($routes));

        return $routes;
    }
}
