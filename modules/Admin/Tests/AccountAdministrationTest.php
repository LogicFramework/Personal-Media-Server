<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;

/**
 * Accounts and profiles managed by an administrator (ADM-01).
 *
 * @internal
 */
final class AccountAdministrationTest extends AdminTestCase
{
    private const NEW_PASSWORD = 'another-Lantern-48';

    public function testCreatesAnAccountThatCanSignIn(): void
    {
        $this->watchAs($this->admin);

        $this->confirmed('admin/users', $this->newAccount('Cristina'))->assertStatus(302);

        $accounts = array_column(service('accounts')->all(), 'id', 'username');
        $created  = $this->account($accounts['cristina']);
        $this->assertNotNull($created);
        $this->assertFalse($created->inGroup(AccountService::ROLE_ADMIN));
        $this->assertSame((int) $this->admin->id, json_decode($this->audited('account.created')[3]['context'], true)['by']);

        $this->session = [];
        $this->submit('login', ['username' => 'cristina', 'password' => self::NEW_PASSWORD])->assertRedirectTo(site_url('profiles'));
    }

    public function testARefusedAccountKeepsNoPasswordInTheSession(): void
    {
        $this->watchAs($this->admin);

        $this->confirmed('admin/users', ['new_password_again' => 'something else 49'] + $this->newAccount('cristina'));

        $this->assertSame(lang('Identity.cli.mismatch'), $this->flashed('error'));
        $this->assertSame('cristina', $this->flashed('old_username'));
        $this->assertStringNotContainsString(self::NEW_PASSWORD, serialize($this->session));
        $this->assertStringNotContainsString(self::PASSWORD, serialize($this->session));
        $this->assertCount(3, service('accounts')->all());
    }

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
        $this->watchAs($this->ana);
        $anasSession = $this->session;

        $this->watchAs($this->admin);
        $ana = (int) $this->ana->id;
        $this->confirmed("admin/users/{$ana}/password", ['new_password' => self::NEW_PASSWORD, 'new_password_again' => self::NEW_PASSWORD]);
        $this->assertSame(lang('Admin.users.passwordSaved'), $this->flashed('message'));
        $this->assertCount(1, $this->audited('account.password_reset'));

        $this->session = $anasSession;
        $this->visit('libraries')->assertRedirectTo(site_url('login'));

        $this->travel(5);
        $this->session = [];
        $this->submit('login', ['username' => 'anamaria', 'password' => self::NEW_PASSWORD])->assertRedirectTo(site_url('profiles'));
        $this->visit('profiles')->assertStatus(200);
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

        $this->session = [];
        $this->submit('login', ['username' => 'anamaria', 'password' => self::PASSWORD])->assertRedirectTo(site_url('login'));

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

    public function testDeletesAnAccountWithItsProfiles(): void
    {
        $this->watchAs($this->admin);
        $bob = (int) $this->bob->id;

        $this->confirmed("admin/users/{$bob}/delete")->assertRedirectTo(site_url('admin/users'));

        $this->assertNull($this->account($bob));
        $this->assertSame(0, $this->db->table('profiles')->where('user_id', $bob)->countAllResults());
        $this->assertSame('bogdan', json_decode($this->audited('account.deleted')[0]['context'], true)['username']);
    }

    public function testRemovesAForgottenPinAndDeletesAProfile(): void
    {
        $profile = $this->createProfile($this->bob, 'Locked', '4821');
        $this->watchAs($this->admin);
        $base = "admin/users/{$this->bob->id}/profiles/{$profile->id}";

        $this->confirmed("{$base}/remove-pin");
        $this->assertFalse(service('profiles')->get($this->bob, $profile->id)->hasPin());

        $this->submit("{$base}/delete");
        $this->assertCount(1, service('profiles')->list($this->bob));
        $this->assertCount(1, $this->audited('profile.pin_removed'));
        $this->assertCount(1, $this->audited('profile.deleted'));
    }

    public function testAProfileIsFoundOnlyUnderItsAccount(): void
    {
        $this->watchAs($this->admin);
        $anas = $this->profiles[(int) $this->ana->id]->id;

        $this->expectException(\CodeIgniter\Exceptions\PageNotFoundException::class);
        $this->confirmed("admin/users/{$this->bob->id}/profiles/{$anas}/delete");
    }

    public function testAnAdministratorCreatesAndRenamesProfilesWithThePassword(): void
    {
        $this->watchAs($this->admin);
        $page = 'admin/users/' . $this->bob->id;

        $this->submit($page . '/profiles', ['name' => 'Junior', 'avatar' => 'cat']);
        $this->assertSame(lang('Identity.error.confirmationRequired'), $this->flashed('error'));
        $this->dontSeeInDatabase('profiles', ['name' => 'Junior']);

        $this->confirmed($page . '/profiles', ['name' => 'Junior', 'avatar' => 'cat']);
        $this->seeInDatabase('profiles', ['name' => 'Junior', 'user_id' => $this->bob->id, 'pin_hash' => null]);
        $id = (int) $this->db->table('profiles')->where('name', 'Junior')->get()->getRow()->id;

        $this->confirmed($page . '/profiles/' . $id . '/rename', ['name' => 'Teen']);
        $this->seeInDatabase('profiles', ['id' => $id, 'name' => 'Teen']);

        // A name the account already has.
        $this->confirmed($page . '/profiles/' . $id . '/rename', ['name' => 'main']);
        $this->assertSame(lang('Identity.error.profileNameTaken'), $this->flashed('error'));
        $this->seeInDatabase('profiles', ['id' => $id, 'name' => 'Teen']);

        $this->assertCount(1, $this->audited('profile.created'));
        $this->assertSame('Junior', json_decode($this->audited('profile.renamed')[0]['context'], true)['from']);
        $this->assertStringContainsString('Teen', $this->body($page));
    }

    public function testAProfileIsOnlyRenamedUnderItsOwnAccountAndByAnAdministrator(): void
    {
        $own = $this->profiles[(int) $this->ana->id]->id;
        $this->watchAs($this->admin);

        try {
            $this->confirmed('admin/users/' . $this->bob->id . '/profiles/' . $own . '/rename', ['name' => 'Taken over']);
            $this->fail('The profile is not the account\'s.');
        } catch (PageNotFoundException) {
            $this->dontSeeInDatabase('profiles', ['name' => 'Taken over']);
        }

        $this->watchAs($this->bob);
        $this->confirmed('admin/users/' . $this->ana->id . '/profiles', ['name' => 'Intruder', 'avatar' => 'cat'])->assertStatus(403);
        $this->dontSeeInDatabase('profiles', ['name' => 'Intruder']);
    }

    /**
     * @return array<string, string>
     */
    private function newAccount(string $username): array
    {
        return ['username' => $username, 'role' => 'member', 'new_password' => self::NEW_PASSWORD, 'new_password_again' => self::NEW_PASSWORD];
    }
}
