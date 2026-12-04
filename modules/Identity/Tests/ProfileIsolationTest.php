<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\Profile;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * One account can never see or use another account's profiles.
 *
 * @internal
 */
final class ProfileIsolationTest extends IdentityTestCase
{
    private User $owner;
    private User $intruder;
    private Profile $profile;
    private Profile $locked;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner    = $this->createAccount('owner');
        $this->intruder = $this->createAccount('intruder', 'admin');
        $this->profile  = $this->createProfile($this->owner, 'Private');
        $this->locked   = $this->createProfile($this->owner, 'Locked', '4821');
        $this->actingAs($this->intruder);
    }

    public function testListsShowOnlyTheOwnProfiles(): void
    {
        $this->assertSame([], $this->json($this->visit('api/v1/profiles'))['data']);
        $this->visit('profiles')->assertDontSee('Private');
    }

    public function testForeignProfilesDoNotExistForTheApi(): void
    {
        foreach ([$this->profile->id, $this->locked->id] as $id) {
            // Neither the PIN nor a valid password of the other account helps.
            $this->api('POST', "api/v1/profiles/{$id}/select", ['pin' => '4821'])->assertStatus(404);
            $this->api('POST', "api/v1/profiles/{$id}/select", ['password' => self::PASSWORD])->assertStatus(404);
            $this->api('PATCH', "api/v1/profiles/{$id}", ['name' => 'Taken', 'password' => self::PASSWORD])->assertStatus(404);
            $this->api('DELETE', "api/v1/profiles/{$id}", ['password' => self::PASSWORD])->assertStatus(404);
        }

        $this->assertSame(['Private', 'Locked'], array_column(service('profiles')->list($this->owner), 'name'));
    }

    public function testForeignProfilesDoNotExistForThePages(): void
    {
        $requests = [
            fn () => $this->visit("profiles/{$this->profile->id}/edit"),
            fn () => $this->visit("profiles/{$this->locked->id}/pin"),
            fn () => $this->submit("profiles/{$this->profile->id}/select"),
            fn () => $this->submit("profiles/{$this->profile->id}", ['name' => 'Taken', 'avatar' => 'fox']),
            fn () => $this->submit("profiles/{$this->profile->id}/delete"),
        ];

        foreach ($requests as $request) {
            try {
                $request();
                $this->fail('A foreign profile was reachable.');
            } catch (PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->seeInDatabase('profiles', ['id' => $this->profile->id, 'name' => 'Private']);
    }

    public function testASessionCannotCarryAProfileToAnotherAccount(): void
    {
        $this->actingAs($this->owner);
        $this->submit("profiles/{$this->profile->id}/select");
        $stolen = $this->session['pms_profile'];

        $this->actingAs($this->intruder);
        $this->session['pms_profile'] = $stolen;
        $this->assertNull($this->json($this->visit('api/v1/me'))['profile']);

        // Even with the account id rewritten, the lookup stays scoped to the account.
        $this->session['pms_profile'] = ['user_id' => (int) $this->intruder->id] + $stolen;
        $this->assertNull($this->json($this->visit('api/v1/me'))['profile']);
    }

    public function testARememberedForeignProfileIsIgnored(): void
    {
        service('superglobals')->setCookieArray(['pms_profile' => (string) $this->profile->id]);

        $this->assertStringEndsWith('/profiles', (string) $this->visit('/')->getRedirectUrl());
    }

    public function testTheSameNameMayExistInTwoAccounts(): void
    {
        $this->api('POST', 'api/v1/profiles', ['name' => 'Private', 'avatar' => 'bear'])->assertStatus(201);
    }

    public function testDeletingAnAccountDeletesItsProfiles(): void
    {
        auth()->getProvider()->delete($this->owner->id, true);

        $this->dontSeeInDatabase('profiles', ['user_id' => $this->owner->id]);
    }
}
