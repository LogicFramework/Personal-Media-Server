<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use App\Session\SqliteHandler;
use CodeIgniter\Shield\Entities\User;
use Config\App;
use Config\Session;
use Modules\Access\Services\AccessException;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Services\PairingState;

/**
 * Regression tests of the security review of 2026-12-14: proxies, idle and expired devices,
 * device limits, sign-in limits, cross-site sign-in and anonymous sessions.
 *
 * @internal
 */
final class SecurityFindingsTest extends AccessTestCase
{
    public function testForwardedAddressesCountOnlyFromConfiguredProxies(): void
    {
        // env() reads $_ENV first, and the containers set the variable (empty) there.
        $before = $_ENV['PMS_TRUSTED_PROXIES'] ?? null;
        $_ENV['PMS_TRUSTED_PROXIES'] = '';
        $this->assertSame([], (new App())->proxyIPs);

        $_ENV['PMS_TRUSTED_PROXIES'] = ' 172.18.0.1, 10.0.0.0/24 fd00::1 ';

        try {
            $this->assertSame(
                ['172.18.0.1' => 'X-Forwarded-For', '10.0.0.0/24' => 'X-Forwarded-For', 'fd00::1' => 'X-Forwarded-For'],
                (new App())->proxyIPs,
            );
        } finally {
            unset($_ENV['PMS_TRUSTED_PROXIES']);

            if ($before !== null) {
                $_ENV['PMS_TRUSTED_PROXIES'] = $before;
            }
        }
    }

    public function testAnIdleDeviceIsNotRevivedByItsRefreshToken(): void
    {
        $member = $this->createAccount('ana');
        $issued = service('appCredentials')->issue($member, 'Phone', 'android', false, '10.0.0.1');

        $this->travel(91 * DAY);

        try {
            service('appCredentials')->refresh($issued['refresh_token'], '10.0.0.1');
            $this->fail('A device unused for 91 days was revived.');
        } catch (AccessException $e) {
            $this->assertSame('invalid_refresh_token', $e->errorCode);
        }

        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
    }

    public function testAnEndedMembershipStopsDeviceTokens(): void
    {
        $member = $this->createAccount('ana');
        $token  = $this->issue($member, 'google_tv', 'TV')->token;
        $this->bearer($token, 'GET', 'api/v1/me')->assertStatus(200);

        db_connect()->table('account_access')->where('user_id', (int) $member->id)->update(['access_expires_at' => time() - 1]);

        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/me'), 401, 'unauthenticated');
    }

    public function testPairingKeepsToTheDeviceLimit(): void
    {
        $member = $this->limited(1);
        $first  = service('pairing')->start('One', 'google_tv', '10.0.0.20');
        $second = service('pairing')->start('Two', 'google_tv', '10.0.0.20');
        $this->assertTrue(service('pairing')->decide($member, $first->userCode, true, '10.0.0.7'));
        $this->assertTrue(service('pairing')->decide($member, $second->userCode, true, '10.0.0.7'));

        $this->assertInstanceOf(IssuedDevice::class, service('pairing')->redeem($first->deviceCode, '10.0.0.20'));
        $this->assertSame(PairingState::Denied, service('pairing')->redeem($second->deviceCode, '10.0.0.20'));
        $this->assertSame(1, db_connect()->table('devices')->countAllResults());

        $third = service('pairing')->start('Three', 'google_tv', '10.0.0.20');

        try {
            service('pairing')->decide($member, $third->userCode, true, '10.0.0.7');
            $this->fail('A device over the limit was approved.');
        } catch (IdentityException $e) {
            $this->assertSame('device_limit_reached', $e->errorCode);
        }

        // Refusing is always possible.
        $this->assertTrue(service('pairing')->decide($member, $third->userCode, false, '10.0.0.7'));
    }

    public function testACrossSiteFormCannotOpenABrowserSession(): void
    {
        $this->admin();

        // What a browser sends for a form of another site.
        $this->headers     = ['Content-Type' => 'text/plain', 'Origin' => 'https://elsewhere.example'];
        $this->requestBody = json_encode(['username' => 'boss', 'password' => self::PASSWORD], JSON_THROW_ON_ERROR);
        $this->assertProblem($this->send('POST', 'api/v1/auth/password'), 403, 'csrf_invalid');
        $this->assertSame(0, db_connect()->table('web_sessions')->countAllResults());

        // An app sends no origin, whatever content type its library chooses.
        $this->headers     = ['Content-Type' => 'text/plain'];
        $this->requestBody = json_encode(['username' => 'boss', 'password' => self::PASSWORD], JSON_THROW_ON_ERROR);
        $this->send('POST', 'api/v1/auth/password')->assertStatus(200);
        $this->anonymous('POST', 'api/v1/auth/password', ['username' => 'boss', 'password' => self::PASSWORD])->assertStatus(200);
    }

    public function testStrangersCannotLockTheAdministratorOutOfAKnownAddress(): void
    {
        $admin = $this->admin();
        service('signIn')->verifyCredentials('boss', self::PASSWORD, '10.0.0.5');

        for ($i = 1; $i <= 60; $i++) {
            try {
                service('attemptThrottle')->hit('boss', '198.51.100.' . $i);
            } catch (IdentityException) {
                // The shared counter is used up.
            }
        }

        try {
            service('signIn')->verifyCredentials('boss', self::PASSWORD, '203.0.113.9');
            $this->fail('A new address passed the used up counter.');
        } catch (IdentityException $e) {
            $this->assertSame('too_many_attempts', $e->errorCode);
        }

        // Where the password worked before, and for someone already signed in.
        service('signIn')->verifyPassword($admin, self::PASSWORD, '203.0.113.9');
        $this->assertSame((int) $admin->id, (int) service('signIn')->verifyCredentials('boss', self::PASSWORD, '10.0.0.5')->id);
    }

    public function testAnIpv6NetworkCountsAsOneAddress(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            service('attemptThrottle')->hitPairingStart('2001:db8:0:1::' . $i);
        }

        // Another network still may.
        service('attemptThrottle')->hitPairingStart('2001:db8:0:2::1');

        $this->expectException(IdentityException::class);
        service('attemptThrottle')->hitPairingStart('2001:db8:0:1:ffff::1');
    }

    public function testAnonymousSessionsAreKeptForADayOnly(): void
    {
        $lifetime = config(Session::class)->expiration;

        foreach (['a' => '__ci_last_regenerate|i:1;csrf_test_name|s:1:"x";', 'b' => '__ci_last_regenerate|i:1;user|a:1:{s:2:"id";i:7;}'] as $id => $data) {
            $handler = new SqliteHandler(config(Session::class), '10.0.0.1');
            $handler->open('', 'ci_session');
            $handler->read(str_repeat($id, 32));
            $this->assertTrue($handler->write(str_repeat($id, 32), $data));
            // A later request that changes nothing keeps the same rule.
            $this->assertTrue($handler->write(str_repeat($id, 32), $data));
            $handler->close();
        }

        $handler->gc($lifetime);
        $this->assertSame(2, db_connect()->table('ci_sessions')->countAllResults());

        db_connect()->query("UPDATE ci_sessions SET timestamp = datetime(timestamp, '-2 days')");
        $handler->gc($lifetime);

        $this->assertSame(1, db_connect()->table('ci_sessions')->countAllResults());
        $this->seeInDatabase('ci_sessions', ['id' => 'ci_session:' . str_repeat('b', 32)]);
    }

    private function limited(int $devices): User
    {
        $member = $this->createAccount('ana');
        db_connect()->table('account_access')->where('user_id', (int) $member->id)->update(['max_devices' => $devices]);

        return $member;
    }
}
