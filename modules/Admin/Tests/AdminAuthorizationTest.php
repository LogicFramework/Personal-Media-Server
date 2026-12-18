<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Services\AccountService;

/**
 * Who may use the administration pages, and when the password is asked again
 * (docs/SECURITY.md, Authorization).
 *
 * @internal
 */
final class AdminAuthorizationTest extends AdminTestCase
{
    public function testEveryAdministrationRouteRefusesMembers(): void
    {
        $this->watchAs($this->ana);
        $routes = $this->adminRoutes();
        $this->assertGreaterThan(18, count($routes));

        foreach ($routes as [$verb, $path]) {
            $response = $verb === 'GET'
                ? $this->visit($path)
                : $this->confirmed($path, ['username' => 'intruder', 'role' => 'admin', 'maxStreams' => '9']);

            $this->assertSame(403, $response->response()->getStatusCode(), "{$verb} {$path}");
        }

        $this->assertCount(3, service('accounts')->all());
        $this->assertFalse($this->account((int) $this->ana->id)->inGroup(AccountService::ROLE_ADMIN));
        $this->assertSame(0, $this->db->table('jobs')->where('type', 'health_check')->countAllResults());
        $this->assertSame([], $this->audited('settings.changed'));
    }

    public function testAnAdministratorNeedsNoProfileSelection(): void
    {
        $this->actingAs($this->admin);

        $this->visit('admin/users')->assertStatus(200);
    }

    public function testOnlyAdministratorsAreOfferedTheAdministration(): void
    {
        $this->watchAs($this->ana);
        $this->assertStringNotContainsString('href="/admin"', $this->body('libraries'));

        $this->watchAs($this->admin);
        $this->assertStringContainsString('href="/admin"', $this->body('libraries'));
    }

    public function testEveryPageRenders(): void
    {
        $this->watchAs($this->admin);

        foreach (
            ['admin', 'admin/users', 'admin/users/' . $this->ana->id, 'admin/users/' . $this->admin->id,
            'admin/jobs', 'admin/jobs?status=failed&page=2', 'admin/streams', 'admin/settings', 'admin/health', 'admin/folders'] as $path
        ) {
            $this->assertStringNotContainsString('Admin.', $this->body($path), $path);
        }
    }

    public function testThePagesAreTranslated(): void
    {
        service('profiles')->update($this->admin, ['locale' => 'ro']);
        $this->watchAs($this->admin);

        $page = $this->body('admin/settings');

        $this->assertStringContainsString('Limite de redare', $page);
        $this->assertStringNotContainsString('Playback limits', $page);
    }

    public function testChangesOfAccountsAndSettingsNeedThePassword(): void
    {
        $this->watchAs($this->admin);
        $ana     = (int) $this->ana->id;
        $changes = [
            ["admin/users/{$ana}/role", ['role' => 'admin']],
            ["admin/users/{$ana}/password", ['new_password' => 'another-Lantern-48', 'new_password_again' => 'another-Lantern-48']],
            ["admin/users/{$ana}/disable", []],
            ["admin/users/{$ana}/enable", []],
            ["admin/users/{$ana}/delete", []],
            ['admin/settings', ['maxStreams' => '5']],
            ['admin/settings/cast', ['castEnabled' => '1', 'castDevice' => 'google_tv_streamer']],
            ['admin/settings/transcoding', ['videoTranscodeEnabled' => '1', 'videoTranscodeMaxHeight' => '720', 'videoEncoder' => 'software']],
            ['admin/settings/reset', []],
        ];

        foreach ($changes as [$path, $fields]) {
            $this->submit($path, $fields)->assertStatus(302);
            $this->assertSame(lang('Identity.error.confirmationRequired'), $this->flashed('error'), $path);

            $this->submit($path, $fields + ['password' => 'not the password'])->assertStatus(302);
            $this->assertSame(lang('Identity.error.invalidPassword'), $this->flashed('error'), $path);
            service('cache')->clean();
        }

        $this->assertCount(3, service('accounts')->all());
        $account = $this->account($ana);
        $this->assertFalse($account->inGroup(AccountService::ROLE_ADMIN));
        $this->assertFalse($account->isBanned());
        $this->assertSame($this->ana->getPasswordHash(), $account->getPasswordHash());
        $this->assertSame([], $this->audited('settings.reset'));
    }

    public function testAConfirmedPasswordCountsForAWhile(): void
    {
        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;

        $this->confirmed("admin/users/{$ana}/disable")->assertStatus(302);
        $this->submit("admin/users/{$ana}/enable")->assertStatus(302);
        $this->assertFalse($this->account($ana)->isBanned());

        $this->travel(config('Identity')->passwordConfirmationSeconds + 1);
        $this->submit("admin/users/{$ana}/disable");

        $this->assertFalse($this->account($ana)->isBanned());
    }

    public function testWithThePasswordNotAskedAgainBeingSignedInIsEnough(): void
    {
        config('Identity')->askPasswordAgain = false;
        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;

        $this->assertStringNotContainsString('name="password"', $this->body('admin/settings'));
        $this->submit("admin/users/{$ana}/disable")->assertStatus(302);
        $this->assertTrue($this->account($ana)->isBanned());

        $this->travel(config('Identity')->passwordConfirmationSeconds + 1);
        $this->submit("admin/users/{$ana}/enable")->assertStatus(302);
        $this->assertFalse($this->account($ana)->isBanned());
    }

    public function testFormsWithoutACsrfTokenAreRejected(): void
    {
        $this->watchAs($this->admin);

        $this->expectException(\CodeIgniter\Security\Exceptions\SecurityException::class);
        $this->send('POST', 'admin/health', []);
    }

    /**
     * @return list<array{string, string}>
     */
    private function adminRoutes(): array
    {
        $collection = service('routes')->loadRoutes();
        $routes     = [];

        foreach (['GET', 'POST'] as $verb) {
            foreach (array_keys($collection->getRoutes($verb, false)) as $pattern) {
                $path = str_replace(['([0-9]+)', '([^/]+)'], [(string) $this->ana->id, '1'], (string) $pattern);

                if ($path === 'admin' || str_starts_with($path, 'admin/')) {
                    $routes[] = [$verb, $path];
                }
            }
        }

        return $routes;
    }
}
