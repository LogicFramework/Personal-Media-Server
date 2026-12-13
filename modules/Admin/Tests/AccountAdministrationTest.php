<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;

/**
 * Accounts managed by an administrator (ADM-01).
 *
 * @internal
 */
final class AccountAdministrationTest extends AdminTestCase
{
    private const NEW_PASSWORD = 'another-Lantern-48';

    public function testAMemberMadeAdministratorAndBackLosesTheLibrariesNotGivenToThem(): void
    {
        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;

        $this->confirmed("admin/users/{$ana}/role", ['role' => 'admin']);
        $this->assertTrue($this->account($ana)->inGroup(AccountService::ROLE_ADMIN));

        // As an administrator it needs no folder; take the one it had away.
        $grant = service('libraryAccess')->allGrants($this->actorOf($this->admin))[0];
        service('libraryAccess')->revoke($this->actorOf($this->admin), $grant->id);
        $this->assertTrue(service('libraries')->get($this->films->id)->enabled);

        $this->confirmed("admin/users/{$ana}/role", ['role' => 'member']);

        $this->assertFalse($this->account($ana)->inGroup(AccountService::ROLE_ADMIN));
        $this->assertFalse(service('libraries')->get($this->films->id)->enabled);
        $this->assertSame(lang('Admin.users.roleSavedDisabled', ['1']), $this->flashed('message'));
        $this->assertCount(2, $this->audited('account.role_changed'));
    }

    public function testNobodyChangesTheirOwnRightsAway(): void
    {
        $this->watchAs($this->admin);
        $self = (int) $this->admin->id;

        foreach (['role', 'disable', 'delete'] as $action) {
            $this->confirmed("admin/users/{$self}/{$action}", ['role' => 'member']);
            $this->assertSame(lang('Identity.error.ownAccount'), $this->flashed('error'), $action);
        }

        $this->assertTrue($this->account($self)->inGroup(AccountService::ROLE_ADMIN));
        $this->assertFalse($this->account($self)->isBanned());
    }

    public function testAnAdministratorWhoLostTheRoleMeanwhileChangesNothing(): void
    {
        $second = $this->createAccount('deputy', AccountService::ROLE_ADMIN);
        service('accounts')->setRole((int) $this->admin->id, (int) $second->id, AccountService::ROLE_MEMBER);

        $this->expectException(IdentityException::class);
        service('accounts')->disable((int) $second->id, (int) $this->admin->id);
    }

    public function testANewPasswordEndsTheOtherSessions(): void
    {
        // Only administrators have a password.
        $deputy = $this->createAccount('deputy', AccountService::ROLE_ADMIN);
        $this->watchAs($deputy);
        $anasSession = $this->session;

        $this->watchAs($this->admin);
        $ana = (int) $deputy->id;
        $this->confirmed("admin/users/{$ana}/password", ['new_password' => self::NEW_PASSWORD, 'new_password_again' => self::NEW_PASSWORD]);
        $this->assertSame(lang('Admin.users.passwordSaved'), $this->flashed('message'));
        $this->assertCount(1, $this->audited('account.password_reset'));

        $this->session = $anasSession;
        $this->visit('libraries')->assertRedirectTo(site_url('login'));

        $this->travel(5);
        $this->session = [];
        $this->submit('login/password', ['username' => 'deputy', 'password' => self::NEW_PASSWORD])->assertRedirectTo(site_url('/'));
        $this->visit('account')->assertStatus(200);
    }

    public function testChangingOnesOwnPasswordKeepsThisSession(): void
    {
        $this->watchAs($this->admin);

        $this->confirmed("admin/users/{$this->admin->id}/password", ['new_password' => self::NEW_PASSWORD, 'new_password_again' => self::NEW_PASSWORD]);

        $this->visit('admin/users')->assertStatus(200);
    }

    public function testAWeakPasswordIsRefused(): void
    {
        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;

        $this->confirmed("admin/users/{$ana}/password", ['new_password' => 'short', 'new_password_again' => 'short']);

        $this->assertNotSame('', $this->flashed('error'));
        $this->assertSame($this->ana->getPasswordHash(), $this->account($ana)->getPasswordHash());
    }

    public function testADisabledAccountIsSignedOutAndStaysOutOfOldSessions(): void
    {
        $this->watchAs($this->ana);
        $anasSession = $this->session;
        $playback    = $this->started($this->mediaFile('film.mp4'));

        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;
        $this->confirmed("admin/users/{$ana}/disable");
        $adminSession = $this->session;

        $this->assertTrue($this->account($ana)->isBanned());
        $this->assertRefused($playback['url']);

        $this->session = $adminSession;
        $this->submit("admin/users/{$ana}/enable");
        $this->assertFalse($this->account($ana)->isBanned());

        $this->session = $anasSession;
        $this->visit('libraries')->assertRedirectTo(site_url('login'));
        $this->assertCount(1, $this->audited('account.disabled'));
        $this->assertCount(1, $this->audited('account.enabled'));
    }

    public function testAnAccountThatOwnsLibrariesIsNotDeleted(): void
    {
        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;

        $this->confirmed("admin/users/{$ana}/delete");

        $this->assertStringContainsString(lang('Admin.users.ownsLibraries'), $this->flashed('error'));
        $this->assertNotNull($this->account($ana));
    }

    public function testDeletingOneselfWithLibrariesNamesTheLibrariesOnThePage(): void
    {
        $this->media->file('root/keeper/films/film.mp4');
        $this->libraryOf($this->admin, 'keeper', 'keeper/films');
        $this->watchAs($this->admin);
        $self = (int) $this->admin->id;

        $this->confirmed("admin/users/{$self}/delete");

        $this->assertStringContainsString(lang('Admin.users.ownsLibraries'), $this->flashed('error'));
        $this->assertNotNull($this->account($self));
    }

    public function testDeletesAnAccountWithItsIdentity(): void
    {
        $this->watchAs($this->admin);
        $bob = (int) $this->bob->id;

        $this->confirmed("admin/users/{$bob}/delete")->assertRedirectTo(site_url('admin/users'));

        $this->assertNull($this->account($bob));
        $this->assertSame(0, $this->db->table('profiles')->where('user_id', $bob)->countAllResults());
        $this->assertSame('bogdan', json_decode($this->audited('account.deleted')[0]['context'], true)['username']);
    }
}
