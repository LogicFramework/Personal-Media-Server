<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Access\Services\DevSignIn;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Identity\Services\AccountService;

/**
 * The one-button sign-in of a development machine: never outside development, never from a
 * host name or an address that is not this machine's, and a guest that is an ordinary member.
 *
 * @internal
 */
final class DevSignInTest extends AccessTestCase
{
    public function testOnlyDevelopmentOnThisMachineMayUseIt(): void
    {
        $allowed = [
            ['localhost', '127.0.0.1'], ['localhost:8091', '172.18.0.1'], ['127.0.0.1:8091', '::1'],
            ['[::1]:8091', '192.168.1.20'], ['pms.localhost', '10.0.0.5'], ['LOCALHOST', 'fd00::1'],
        ];

        foreach ($allowed as [$host, $address]) {
            $this->assertTrue(DevSignIn::allowed('development', $host, $address), "{$host} from {$address}");
        }

        $refused = [
            ['production', 'localhost', '127.0.0.1'],
            ['testing', 'localhost', '127.0.0.1'],
            ['development', 'tv.subhi.ro', '127.0.0.1'],
            ['development', 'localhost.example.com', '127.0.0.1'],
            ['development', '192.168.1.20', '192.168.1.20'],
            ['development', '', '127.0.0.1'],
            ['development', 'localhost', '8.8.8.8'],
            ['development', 'localhost', '2a00:1450::1'],
            ['development', 'localhost', 'not an address'],
        ];

        foreach ($refused as [$environment, $host, $address]) {
            $this->assertFalse(DevSignIn::allowed($environment, $host, $address), "{$environment}, {$host} from {$address}");
        }
    }

    public function testOutsideDevelopmentThereIsNoSuchPageAndNoButton(): void
    {
        $this->admin();

        foreach (['admin', 'guest'] as $who) {
            try {
                $this->submit("login/dev/{$who}")->assertStatus(404);
            } catch (PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertNull(service('signIn')->currentUser());
        $this->assertStringNotContainsString('/login/dev/', (string) $this->visit('login')->response()->getBody());
    }

    public function testTheGuestIsOneMemberWhoSeesWhatIsShared(): void
    {
        $admin = $this->admin();
        $guest = service('devSignIn')->guest();

        $this->assertTrue($guest->inGroup(AccountService::ROLE_MEMBER));
        $this->assertFalse($guest->inGroup(AccountService::ROLE_ADMIN));
        $this->assertSame(DevSignIn::GUEST_EMAIL, service('members')->byUser((int) $guest->id)['email']);
        $this->assertSame(['all'], array_column(service('accessGrants')->active((int) $guest->id), 'scope'));
        $this->assertSame((int) $admin->id, (int) service('members')->byUser((int) $guest->id)['invited_by']);

        // The same account every time.
        $this->assertSame((int) $guest->id, (int) service('devSignIn')->guest()->id);
        $this->assertSame((int) $admin->id, (int) service('devSignIn')->admin()?->id);
    }
}
