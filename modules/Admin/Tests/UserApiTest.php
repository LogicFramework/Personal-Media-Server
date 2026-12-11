<?php

declare(strict_types=1);

namespace Modules\Admin\Tests;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Admin\Tests\Support\AdminTestCase;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Tests\Support\SignedInApp;

/**
 * Accounts, their profiles and devices as the app of an administrator manages
 * them (ADM-01).
 *
 * @internal
 */
final class UserApiTest extends AdminTestCase
{
    use SignedInApp;

    private const NEW_PASSWORD = 'another-Lantern-48';

    private const LONG_ID = '99999999999999999999';

    private const TIMESTAMP = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D';

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');
        Services::resetSingle('profiles');
    }

    public function testListsAccounts(): void
    {
        $token = $this->app($this->admin);

        $list = $this->read200($token, 'users');

        $this->assertSame(['page' => 1, 'per_page' => 50, 'total' => 3], $list['meta']);
        $this->assertSame(['anamaria', 'bogdan', 'keeper'], array_column($list['data'], 'username'));
        $this->assertSame(
            ['id' => (int) $this->admin->id, 'username' => 'keeper', 'role' => 'admin', 'disabled' => false],
            $list['data'][2],
        );

        $second = $this->read200($token, 'users?per_page=2&page=2');
        $this->assertSame(['page' => 2, 'per_page' => 2, 'total' => 3], $second['meta']);
        $this->assertSame(['keeper'], array_column($second['data'], 'username'));
    }

    public function testShowsAnAccount(): void
    {
        $this->createProfile($this->ana, 'Locked', '4821');
        $anaToken = $this->app($this->ana);
        $token    = $this->app($this->admin);

        $response = $this->send200($token, 'users/' . $this->ana->id);
        $account  = $this->json($response);

        $this->assertSame(['id', 'username', 'role', 'disabled', 'is_self', 'profiles', 'libraries', 'devices'], array_keys($account));
        $this->assertSame(['anamaria', 'member', false, false], [$account['username'], $account['role'], $account['disabled'], $account['is_self']]);
        $this->assertSame(['Main', 'Locked'], array_column($account['profiles'], 'name'));
        $this->assertSame([false, true], array_column($account['profiles'], 'has_pin'));
        $this->assertSame([['id' => $this->films->id, 'name' => $this->films->name]], $account['libraries']);
        $this->assertCount(1, $account['devices']);
        $this->assertSame(['id', 'name', 'platform', 'scope', 'created_at', 'last_used_at', 'current'], array_keys($account['devices'][0]));
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $account['devices'][0]['created_at']);
        $this->assertMatchesRegularExpression(self::TIMESTAMP, $account['devices'][0]['last_used_at']);
        $this->assertFalse($account['devices'][0]['current']);

        $body = (string) $response->response()->getBody();

        foreach (['hash', 'argon2', '@pms.invalid', $anaToken, $token] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }

        $own = $this->read200($token, 'users/' . $this->admin->id);
        $this->assertTrue($own['is_self']);
        $this->assertSame([true], array_column($own['devices'], 'current'));

        foreach (['999', '0', self::LONG_ID] as $id) {
            $this->assertProblem($this->write($token, 'GET', 'users/' . $id), 404, 'not_found');
        }
    }

    public function testEveryChangeNeedsAConfirmedPassword(): void
    {
        $locked = $this->createProfile($this->bob, 'Locked', '4821');
        $device = service('devices')->create($this->ana, 'Tablet', 'android', false, null)->device;
        $this->freshServices();
        $token  = $this->app($this->admin);
        $before = $this->db->table('audit_events')->countAllResults();

        foreach ($this->writes((string) $this->ana->id, (string) $device->id, (string) $this->bob->id, (string) $locked->id) as [$method, $path, $body]) {
            $this->assertProblem($this->write($token, $method, $path, $body), 403, 'password_confirmation_required');
        }

        // A missing account is said before the password is asked for.
        foreach (['999', self::LONG_ID] as $missing) {
            foreach ($this->writes($missing, '1', $missing, '1') as [$method, $path, $body]) {
                if ($path !== 'users') {
                    $this->assertProblem($this->write($token, $method, $path, $body), 404, 'not_found');
                }
            }
        }

        $this->assertSame($before, $this->db->table('audit_events')->countAllResults());
        $this->assertCount(3, service('accounts')->all());
        $this->assertCount(2, service('profiles')->list($this->bob));
        $this->seeInDatabase('devices', ['id' => $device->id]);
    }

    public function testCreatesAnAccount(): void
    {
        $token = $this->confirmedApp();

        $response = $this->write($token, 'POST', 'users', ['username' => 'Cristina', 'password' => self::NEW_PASSWORD, 'role' => 'member']);

        $response->assertStatus(201);
        $created = $this->json($response);
        $this->assertSame(['id', 'username', 'role', 'disabled'], array_keys($created));
        $this->assertSame(['cristina', 'member', false], [$created['username'], $created['role'], $created['disabled']]);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, (string) $response->response()->getBody());
        $audit = $this->audited('account.created')[3];
        $this->assertSame((int) $this->admin->id, json_decode($audit['context'], true)['by']);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, $audit['context']);
        $this->anonymous('POST', 'api/v1/devices', ['username' => 'cristina', 'password' => self::NEW_PASSWORD, 'name' => 'Phone', 'platform' => 'android'])
            ->assertStatus(201);
    }

    public function testARefusedAccountIsNotCreated(): void
    {
        $token = $this->confirmedApp();
        $valid = ['username' => 'cristina', 'password' => self::NEW_PASSWORD, 'role' => 'member'];

        foreach (
            [
                [['username' => 'bogdan'] + $valid, 'username'],
                [['password' => 'short'] + $valid, 'password'],
                [['password' => ['x']] + $valid, 'password'],
                [['role' => 'owner'] + $valid, 'role'],
            ] as [$body, $field]
        ) {
            $response = $this->write($token, 'POST', 'users', $body);
            $this->assertProblem($response, 422, 'validation_failed');
            $this->assertSame([$field], array_keys($this->json($response)['errors']));
        }

        $response = $this->write($token, 'POST', 'users', [1]);
        $this->assertProblem($response, 422, 'validation_failed');
        $this->assertSame(['body'], array_keys($this->json($response)['errors']));

        $this->assertCount(3, service('accounts')->all());
    }

    public function testOwnAccountIsProtected(): void
    {
        $token = $this->confirmedApp();
        $self  = 'users/' . $this->admin->id;
        $hash  = $this->admin->getPasswordHash();

        foreach (
            [
                ['PUT', $self . '/role', ['role' => 'member']],
                ['PUT', $self . '/password', ['password' => self::NEW_PASSWORD]],
                ['POST', $self . '/disable', null],
                ['POST', $self . '/enable', null],
                ['DELETE', $self, null],
            ] as [$method, $path, $body]
        ) {
            $this->assertProblem($this->write($token, $method, $path, $body), 403, 'own_account');
        }

        $account = $this->account((int) $this->admin->id);
        $this->assertTrue($account->inGroup(AccountService::ROLE_ADMIN));
        $this->assertFalse($account->isBanned());
        $this->assertSame($hash, $account->getPasswordHash());
        $this->assertSame([], $this->audited('account.password_reset'));
        $this->send200($token, 'overview');
    }

    public function testDeletingOneselfIsRefusedAsOnesOwnAccountEvenWithLibraries(): void
    {
        $this->media->file('root/keeper/films/film.mp4');
        $this->libraryOf($this->admin, 'keeper', 'keeper/films');
        $token = $this->confirmedApp();

        $this->assertProblem($this->write($token, 'DELETE', 'users/' . $this->admin->id), 403, 'own_account');

        $this->assertNotNull($this->account((int) $this->admin->id));
        $this->assertSame([], $this->audited('account.deleted'));
    }

    public function testAPasswordResetEndsThatAccountsDevicesAndGrants(): void
    {
        $this->watchAs($this->ana);
        $playback = $this->started($this->mediaFile('film.mp4'));
        $anaToken = $this->app($this->ana);
        $token    = $this->confirmedApp();

        $this->write($token, 'PUT', 'users/' . $this->ana->id . '/password', ['password' => self::NEW_PASSWORD])->assertStatus(204);

        $this->assertProblem($this->bearer($anaToken, 'GET', 'api/v1/me'), 401, 'unauthenticated');
        $this->assertRefused($playback['url']);
        $this->assertSame(
            0,
            $this->db->table('playback_sessions')->where('user_id', $this->ana->id)->where('revoked_at', null)->countAllResults(),
        );
        $audit = $this->audited('account.password_reset');
        $this->assertCount(1, $audit);
        $this->assertSame((int) $this->admin->id, (int) $audit[0]['user_id']);
        $this->assertStringNotContainsString(self::NEW_PASSWORD, $audit[0]['context']);
        $this->send200($token, 'overview');
    }

    public function testAWeakNewPasswordIsRefused(): void
    {
        $token = $this->confirmedApp();

        $response = $this->write($token, 'PUT', 'users/' . $this->ana->id . '/password', ['password' => 'short']);

        $this->assertProblem($response, 422, 'validation_failed');
        $this->assertSame(['password'], array_keys($this->json($response)['errors']));
        $this->assertSame($this->ana->getPasswordHash(), $this->account((int) $this->ana->id)->getPasswordHash());
    }

    public function testDisablesAndEnablesAnAccount(): void
    {
        $this->watchAs($this->ana);
        $playback = $this->started($this->mediaFile('film.mp4'));
        $anaToken = $this->app($this->ana);
        $token    = $this->confirmedApp();
        $path     = 'users/' . $this->ana->id;

        $this->write($token, 'POST', $path . '/disable')->assertStatus(204);

        $this->assertTrue($this->read200($token, $path)['disabled']);
        $this->assertProblem($this->bearer($anaToken, 'GET', 'api/v1/me'), 401, 'unauthenticated');
        $this->assertRefused($playback['url']);

        $this->write($token, 'POST', $path . '/enable')->assertStatus(204);

        $this->assertFalse($this->read200($token, $path)['disabled']);
        $this->assertProblem($this->bearer($anaToken, 'GET', 'api/v1/me'), 401, 'unauthenticated');
        $this->assertCount(1, $this->audited('account.disabled'));
        $this->assertCount(1, $this->audited('account.enabled'));
    }

    public function testDemotingDisablesUngrantedLibraries(): void
    {
        $token = $this->confirmedApp();
        $path  = 'users/' . $this->ana->id . '/role';

        $promoted = $this->write($token, 'PUT', $path, ['role' => 'admin']);
        $promoted->assertStatus(200);
        $this->assertSame(['disabled_libraries' => 0], $this->json($promoted));

        // As an administrator it needs no folder; take the one it had away.
        $grant = service('libraryAccess')->allGrants($this->actorOf($this->admin))[0];
        service('libraryAccess')->revoke($this->actorOf($this->admin), $grant->id);

        $demoted = $this->write($token, 'PUT', $path, ['role' => 'member']);
        $demoted->assertStatus(200);
        $this->assertSame(['disabled_libraries' => 1], $this->json($demoted));
        $this->assertFalse(service('libraries')->get($this->films->id)->enabled);
        $this->assertCount(2, $this->audited('account.role_changed'));
    }

    public function testAMemberMadeFromAnAdministratorLosesTheAdministrationAtOnce(): void
    {
        $deputy = $this->createAccount('deputy', AccountService::ROLE_ADMIN);
        $this->createProfile($deputy, 'Main');
        $theirs = $this->app($deputy);
        $token  = $this->confirmedApp();
        $this->send200($theirs, 'overview');

        $this->write($token, 'PUT', 'users/' . $deputy->id . '/role', ['role' => 'member'])->assertStatus(200);

        $this->assertProblem($this->bearer($theirs, 'GET', 'api/v1/admin/overview'), 403, 'forbidden');
    }

    public function testAnAccountThatOwnsLibrariesIsNotDeleted(): void
    {
        $token = $this->confirmedApp();

        $response = $this->write($token, 'DELETE', 'users/' . $this->ana->id);

        $this->assertProblem($response, 422, 'validation_failed');
        $this->assertSame(['account' => lang('Admin.users.ownsLibraries')], $this->json($response)['errors']);
        $this->assertNotNull($this->account((int) $this->ana->id));
        $this->assertSame([], $this->audited('account.deleted'));
    }

    public function testDeletesAnAccount(): void
    {
        $token = $this->confirmedApp();
        $bob   = (int) $this->bob->id;

        $this->write($token, 'DELETE', 'users/' . $bob)->assertStatus(204);

        $this->assertNull($this->account($bob));
        $this->assertSame(0, $this->db->table('profiles')->where('user_id', $bob)->countAllResults());
        $this->assertCount(1, $this->audited('account.deleted'));
        $this->assertProblem($this->write($token, 'DELETE', 'users/' . $bob), 404, 'not_found');
    }

    public function testManagesProfilesAndDevices(): void
    {
        $locked   = $this->createProfile($this->bob, 'Locked', '4821');
        $bobToken = $this->app($this->bob);
        $device   = service('devices')->forAccount((int) $this->bob->id)[0];
        $token    = $this->confirmedApp();
        $base     = 'users/' . $this->bob->id . '/profiles';

        $response = $this->write($token, 'POST', $base, ['name' => 'Junior', 'avatar' => 'cat']);
        $response->assertStatus(201);
        $junior = $this->json($response);
        $this->assertSame(['Junior', 'cat', false, 'en'], [$junior['name'], $junior['avatar'], $junior['has_pin'], $junior['locale']]);
        $this->assertArrayNotHasKey('pin_hash', $junior);

        $renamed = $this->write($token, 'PATCH', $base . '/' . $junior['id'], ['name' => 'Teen']);
        $renamed->assertStatus(200);
        $this->assertSame(['id' => $junior['id'], 'name' => 'Teen'], array_slice($this->json($renamed), 0, 2, true));

        $taken = $this->write($token, 'PATCH', $base . '/' . $junior['id'], ['name' => 'Locked']);
        $this->assertProblem($taken, 422, 'validation_failed');
        $this->assertSame(['name'], array_keys($this->json($taken)['errors']));

        $this->write($token, 'DELETE', $base . '/' . $locked->id . '/pin')->assertStatus(204);
        $this->freshServices();
        $this->assertFalse(service('profiles')->get($this->bob, $locked->id)->hasPin());

        $this->write($token, 'DELETE', $base . '/' . $junior['id'])->assertStatus(204);
        $this->dontSeeInDatabase('profiles', ['id' => $junior['id']]);

        foreach (['profile.created', 'profile.renamed', 'profile.pin_removed', 'profile.deleted'] as $event) {
            $this->assertCount(1, $this->audited($event), $event);
        }

        $this->write($token, 'DELETE', 'users/' . $this->bob->id . '/devices/' . $device->id)->assertStatus(204);

        $this->assertProblem($this->bearer($bobToken, 'GET', 'api/v1/me'), 401, 'unauthenticated');
        $this->assertSame((int) $this->admin->id, json_decode($this->audited('device.revoked')[0]['context'], true)['by']);
    }

    public function testProfilesAndDevicesAreFoundOnlyUnderTheirAccount(): void
    {
        $this->app($this->ana);
        $device = service('devices')->forAccount((int) $this->ana->id)[0];
        $anas   = $this->profiles[(int) $this->ana->id]->id;
        $token  = $this->confirmedApp();
        $base   = 'users/' . $this->bob->id;

        foreach (
            [
                ['PATCH', $base . '/profiles/' . $anas, ['name' => 'Taken over']],
                ['DELETE', $base . '/profiles/' . $anas . '/pin', null],
                ['DELETE', $base . '/profiles/' . $anas, null],
                ['DELETE', $base . '/profiles/' . self::LONG_ID, null],
                ['DELETE', $base . '/devices/' . $device->id, null],
                ['DELETE', $base . '/devices/' . self::LONG_ID, null],
            ] as [$method, $path, $body]
        ) {
            $this->assertProblem($this->write($token, $method, $path, $body), 404, 'not_found');
        }

        $this->seeInDatabase('profiles', ['id' => $anas, 'name' => 'Main']);
        $this->seeInDatabase('devices', ['id' => $device->id]);
    }

    public function testResponsesMatchTheDescription(): void
    {
        $this->app($this->ana);
        $token    = $this->app($this->admin);
        $list     = $this->read200($token, 'users');
        $account  = $this->read200($token, 'users/' . $this->ana->id);
        $document = json_decode((string) file_get_contents(ROOTPATH . 'docs/openapi.yaml'), true, 512, JSON_THROW_ON_ERROR);
        $schemas  = $document['components']['schemas'];

        $this->assertSame(array_keys($schemas['AccountEntry']['properties']), array_keys($list['data'][0]));
        $this->assertSame(
            [...array_keys($schemas['AccountEntry']['properties']), ...array_keys($schemas['AccountDetails']['allOf'][1]['properties'])],
            array_keys($account),
        );
    }

    /**
     * Every route that changes something of an account.
     *
     * @return list<array{string, string, array<string, mixed>|null}>
     */
    private function writes(string $user, string $device, string $owner, string $profile): array
    {
        $base     = 'users/' . $user;
        $profiles = 'users/' . $owner . '/profiles';

        return [
            ['POST', 'users', ['username' => 'cristina', 'password' => self::NEW_PASSWORD, 'role' => 'member']],
            ['PUT', $base . '/role', ['role' => 'admin']],
            ['PUT', $base . '/password', ['password' => self::NEW_PASSWORD]],
            ['POST', $base . '/disable', null],
            ['POST', $base . '/enable', null],
            ['DELETE', $base, null],
            ['DELETE', $base . '/devices/' . $device, null],
            ['POST', $profiles, ['name' => 'Junior', 'avatar' => 'cat']],
            ['PATCH', $profiles . '/' . $profile, ['name' => 'Teen']],
            ['DELETE', $profiles . '/' . $profile . '/pin', null],
            ['DELETE', $profiles . '/' . $profile, null],
        ];
    }

    /** The token of an administrator whose password was just confirmed. */
    private function confirmedApp(): string
    {
        $token = $this->app($this->admin);
        $this->confirm($token);

        return $token;
    }

    /** @param array<array-key, mixed>|null $body */
    private function write(string $token, string $method, string $path, ?array $body = null): TestResponse
    {
        return $this->bearer($token, $method, 'api/v1/admin/' . $path, $body);
    }

    private function send200(string $token, string $path): TestResponse
    {
        $response = $this->write($token, 'GET', $path);
        $response->assertStatus(200);

        return $response;
    }

    /** @return array<string, mixed> */
    private function read200(string $token, string $path): array
    {
        return $this->json($this->send200($token, $path));
    }
}
