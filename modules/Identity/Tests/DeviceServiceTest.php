<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Events\Events;
use CodeIgniter\Shield\Authentication\Authenticators\Session;
use CodeIgniter\Shield\Entities\User;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\DeviceRevoked;
use Modules\Identity\Services\DeviceService;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * Per-device access tokens (docs/superpowers/specs/2026-12-10-client-api-design.md, section 5).
 *
 * @internal
 */
final class DeviceServiceTest extends IdentityTestCase
{
    private const DAY_SECONDS = 86_400;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ana = $this->createAccount('ana');
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        Services::resetSingle('devices');
        // It keeps the "sessions ended" time of the previous test's database.
        Services::resetSingle('settings');
    }

    public function testPasswordSignInOnAPhoneIsFull(): void
    {
        foreach (['android', 'ios'] as $platform) {
            $issued = $this->issue($this->ana, $platform);

            $this->assertSame('full', $issued->device->scope, $platform);
            $this->assertFalse($issued->device->isView(), $platform);
        }

        $device = $this->issue($this->ana, 'android', name: '  Ana phone  ')->device;

        $this->assertSame('Ana phone', $device->name);
        $this->assertSame('android', $device->platform);
        $this->assertSame((int) $this->ana->id, $device->userId);
        $this->assertSame([], $device->state);
        $this->seeInDatabase('audit_events', ['event' => 'device.added', 'user_id' => $this->ana->id, 'ip' => '10.0.0.7']);
    }

    public function testATelevisionIsAlwaysViewOnly(): void
    {
        foreach (['google_tv', 'webos', 'tizen'] as $platform) {
            $issued = $this->issue($this->ana, $platform);

            $this->assertSame('view', $issued->device->scope, $platform);
            $this->assertTrue($issued->device->isView(), $platform);
        }
    }

    public function testPairingIsViewOnlyOnAPhoneToo(): void
    {
        $this->assertTrue($this->issue($this->ana, 'android', paired: true)->device->isView());
        $this->assertTrue($this->issue($this->ana, 'ios', paired: true)->device->isView());
    }

    public function testUnknownPlatformAndBlankNameAreRefused(): void
    {
        foreach (
            [
            ['platform', 'Phone', 'windows'],
            ['platform', 'Phone', ''],
            ['name', '   ', 'android'],
            ['name', str_repeat('a', 61), 'android'],
            ['name', "Pho\nne", 'android'],
            ] as [$field, $name, $platform]
        ) {
            try {
                service('devices')->create($this->ana, $name, $platform, false, null);
                $this->fail("Accepted a bad {$field}.");
            } catch (IdentityException $e) {
                $this->assertSame('validation_failed', $e->errorCode);
                $this->assertSame([$field], array_keys($e->errors));
            }
        }

        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
        $this->assertSame(0, db_connect()->table('auth_identities')->where('type', 'access_token')->countAllResults());
        $this->assertSame(60, mb_strlen($this->issue($this->ana, name: str_repeat('ă', 60))->device->name));
    }

    public function testJoinersInANameAreAcceptedAndOtherInvisibleCharactersAreNot(): void
    {
        // Persian is written with U+200C inside words; U+200D joins emoji.
        foreach (["\u{06AF}\u{0648}\u{0634}\u{06CC} \u{0645}\u{0646}\u{200C}\u{0647}\u{0627}", "TV \u{1F468}\u{200D}\u{1F4BB}"] as $name) {
            $this->assertSame($name, service('devices')->checkDetails($name, 'android'));
        }

        // A reordering or invisible character, and a name nobody could see.
        foreach (["Phone\u{202E}", "Pho\u{200B}ne", "\u{200C}", " \u{200D} \u{200C} "] as $name) {
            try {
                service('devices')->checkDetails($name, 'android');
                $this->fail('Accepted ' . bin2hex($name));
            } catch (IdentityException $e) {
                $this->assertSame(['name'], array_keys($e->errors));
            }
        }
    }

    public function testTheTokenAuthenticatesItsAccountAndDevice(): void
    {
        $issued = $this->issue($this->ana);

        [$account, $device] = service('devices')->authenticate($issued->token);

        $this->assertSame((int) $this->ana->id, (int) $account->id);
        $this->assertSame($issued->device->id, $device->id);
        $this->assertNotNull($device->lastUsedAt);
        // The web keeps asking the session, not the token.
        $this->assertInstanceOf(Session::class, auth()->getAuthenticator());
    }

    public function testTheTokenIsNotStored(): void
    {
        $token = $this->issue($this->ana)->token;
        service('devices')->authenticate($token);

        foreach (['devices', 'auth_identities', 'audit_events', 'auth_token_logins'] as $table) {
            foreach (db_connect()->table($table)->get()->getResultArray() as $row) {
                foreach ($row as $column => $value) {
                    $this->assertStringNotContainsString($token, (string) $value, "{$table}.{$column}");
                }
            }
        }
    }

    public function testRevokedExpiredAndForeignTokensDoNotAuthenticate(): void
    {
        $devices = service('devices');
        $bob     = $this->createAccount('bob');
        $issued  = $this->issue($this->ana);
        $kept    = $this->issue($this->ana);

        $this->assertFalse($devices->revoke((int) $bob->id, $issued->device->id));
        $this->assertNotNull($devices->authenticate($issued->token));

        $revoked  = [];
        $listener = static function (mixed ...$arguments) use (&$revoked): void {
            $revoked[] = $arguments;
        };
        Events::on(DeviceService::REVOKED, $listener);

        try {
            $this->assertTrue($devices->revoke((int) $this->ana->id, $issued->device->id, '10.0.0.8'));
            $this->assertFalse($devices->revoke((int) $this->ana->id, $issued->device->id));
        } finally {
            Events::removeListener(DeviceService::REVOKED, $listener);
        }

        $this->assertEquals([[new DeviceRevoked((int) $this->ana->id, $issued->device->id)]], $revoked);
        $this->assertNull($devices->authenticate($issued->token));
        $this->assertNull($devices->authenticate('made-up-token'));
        $this->assertNull($devices->authenticate(''));
        $this->assertNotNull($devices->authenticate($kept->token));
        $this->dontSeeInDatabase('devices', ['id' => $issued->device->id]);
        $this->dontSeeInDatabase('auth_identities', ['id' => $issued->device->identityId]);
        $this->seeInDatabase('audit_events', ['event' => 'device.revoked', 'user_id' => $this->ana->id, 'ip' => '10.0.0.8']);
    }

    public function testATokenEndsAfterNinetyDaysWithoutUse(): void
    {
        $used   = $this->issue($this->ana);
        $unused = $this->issue($this->ana);

        // Use keeps it alive, with no absolute limit.
        for ($i = 0; $i < 5; $i++) {
            $this->travel(89 * self::DAY_SECONDS);
            $this->assertNotNull(service('devices')->authenticate($used->token));
        }

        $this->assertSame([$used->device->id], $this->listed($this->ana));
        $this->assertNull(service('devices')->authenticate($unused->token));

        $this->travel(91 * self::DAY_SECONDS);

        $this->assertSame([], $this->listed($this->ana));
        $this->assertNull(service('devices')->authenticate($used->token));
    }

    public function testSigningOutEveryoneEndsDeviceTokens(): void
    {
        $root = $this->createAccount('root', AccountService::ROLE_ADMIN);
        $bob  = $this->createAccount('bob');
        $ana  = $this->issue($this->ana);
        $bobs = $this->issue($bob);

        service('accounts')->setPassword((int) $root->id, (int) $this->ana->id, 'another-Harbour-93');

        $this->assertNull(service('devices')->authenticate($ana->token));
        $this->assertSame([], $this->listed($this->ana));
        $this->assertNotNull(service('devices')->authenticate($bobs->token));

        service('accounts')->disable((int) $root->id, (int) $bob->id);

        $this->assertNull(service('devices')->authenticate($bobs->token));
        $this->assertSame([], $this->listed($bob));

        // Enabling the account does not bring its old tokens back.
        service('accounts')->enable((int) $root->id, (int) $bob->id);

        $this->assertNull(service('devices')->authenticate($bobs->token));

        // A sign-in after that moment works.
        $this->travel(1);
        $this->assertNotNull(service('devices')->authenticate($this->issue($this->ana)->token));
    }

    public function testABannedAccountDoesNotAuthenticate(): void
    {
        $issued = $this->issue($this->ana);
        $this->ana->ban();

        $this->assertNull(service('devices')->authenticate($issued->token));
    }

    public function testATokenWithoutADeviceDoesNotAuthenticate(): void
    {
        $token = $this->ana->generateAccessToken('stray')->toRawArray()['raw_token'];

        $this->assertNull(service('devices')->authenticate($token));
    }

    public function testStateIsKeptPerDevice(): void
    {
        $one = $this->issue($this->ana);
        $two = $this->issue($this->ana);

        service('devices')->saveState($one->device->id, ['profile' => 3]);

        $this->assertSame(['profile' => 3], service('devices')->authenticate($one->token)[1]->state);
        $this->assertSame([], service('devices')->authenticate($two->token)[1]->state);

        service('devices')->saveState($one->device->id, []);

        $this->seeInDatabase('devices', ['id' => $one->device->id, 'state' => '{}']);
    }

    public function testTheListHoldsTheAccountsOwnDevices(): void
    {
        $one = $this->issue($this->ana);
        $this->issue($this->createAccount('bob'));
        $two = $this->issue($this->ana, 'tizen');

        $this->assertContainsOnlyInstancesOf(Device::class, service('devices')->forAccount((int) $this->ana->id));
        $this->assertSame([$one->device->id, $two->device->id], $this->listed($this->ana));
    }

    public function testDeletingTheAccountRemovesItsDevices(): void
    {
        $root = $this->createAccount('root', AccountService::ROLE_ADMIN);
        $this->issue($this->ana);

        service('accounts')->delete((int) $root->id, (int) $this->ana->id);

        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
    }

    private function issue(User $account, string $platform = 'android', bool $paired = false, string $name = 'Phone'): IssuedDevice
    {
        return service('devices')->create($account, $name, $platform, $paired, '10.0.0.7');
    }

    /**
     * @return list<int>
     */
    private function listed(User $account): array
    {
        return array_map(
            static fn (Device $device): int => $device->id,
            service('devices')->forAccount((int) $account->id),
        );
    }
}
