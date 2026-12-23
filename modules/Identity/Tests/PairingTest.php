<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Events\Events;
use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Services\Pairing;
use Modules\Identity\Services\PairingService;
use Modules\Identity\Services\PairingState;
use Modules\Identity\Tests\Support\DeviceTestCase;

/**
 * Connecting a television with a code (docs/superpowers/specs/2026-12-10-client-api-design.md, section 5).
 *
 * @internal
 */
final class PairingTest extends DeviceTestCase
{
    private const ADDRESS = '10.0.0.20';

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ana = $this->createAccount('ana');
    }

    public function testApprovedCodeGivesOneViewToken(): void
    {
        // A phone platform: it is the code that makes the device view only.
        $started = $this->startOverHttp(['name' => 'Living room', 'platform' => 'android']);

        $started->assertStatus(201);
        $this->assertStringContainsString('no-store', $started->response()->getHeaderLine('Cache-Control'));
        $pairing = $this->json($started);
        $this->assertSame(['device_code', 'user_code', 'verification_url', 'expires_in', 'interval'], array_keys($pairing));
        $this->assertMatchesRegularExpression('/\A[BCDFGHJKLMNPQRSTVWXZ2-9]{4}-[BCDFGHJKLMNPQRSTVWXZ2-9]{4}\z/', $pairing['user_code']);
        $this->assertSame(site_url('pair'), $pairing['verification_url']);
        $this->assertSame(600, $pairing['expires_in']);
        $this->assertSame(5, $pairing['interval']);

        $waiting = $this->poll($pairing['device_code']);
        $waiting->assertStatus(202);
        $this->assertSame(['status' => 'authorization_pending'], $this->json($waiting));

        $this->assertTrue(service('pairing')->decide($this->ana, $pairing['user_code'], true, '10.0.0.7'));
        $this->seeInDatabase('audit_events', ['event' => 'device.pairing_approved', 'user_id' => $this->ana->id, 'ip' => '10.0.0.7']);
        // Decided once: neither answer can be changed.
        $this->assertFalse(service('pairing')->decide($this->ana, $pairing['user_code'], false, '10.0.0.7'));
        $this->signInAna();
        $this->assertNull(service('pairing')->find($pairing['user_code'], self::ADDRESS));

        $response = $this->poll($pairing['device_code']);

        $response->assertStatus(200);
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
        $issued = $this->json($response);
        $this->assertSame(['token', 'device', 'account'], array_keys($issued));
        $this->assertSame(['name' => 'Living room', 'platform' => 'android', 'scope' => 'view'], array_diff_key($issued['device'], ['id' => 0]));
        $this->assertSame(
            ['id' => (int) $this->ana->id, 'username' => 'ana', 'role' => AccountService::ROLE_MEMBER],
            $issued['account'],
        );
        $this->bearer($issued['token'], 'GET', 'api/v1/me')->assertStatus(200);

        $this->assertProblem($this->poll($pairing['device_code']), 410, 'expired');
        $this->assertSame(1, db_connect()->table('devices')->countAllResults());
    }

    public function testTwoRedemptionsIssueOneToken(): void
    {
        $pairing = $this->start();
        $this->assertTrue(service('pairing')->decide($this->ana, $pairing->userCode, true, self::ADDRESS));

        $first  = service('pairing')->redeem($pairing->deviceCode, self::ADDRESS);
        $second = service('pairing')->redeem($pairing->deviceCode, self::ADDRESS);

        $this->assertInstanceOf(IssuedDevice::class, $first);
        $this->assertSame(PairingState::Expired, $second);
        $this->assertSame(1, db_connect()->table('devices')->countAllResults());
        $this->assertSame(1, db_connect()->table('auth_identities')->where('type', 'access_token')->countAllResults());
    }

    public function testRefusedAndExpiredCodes(): void
    {
        $refused = $this->start();
        $this->assertTrue(service('pairing')->decide($this->ana, $refused->userCode, false, self::ADDRESS));
        $this->seeInDatabase('audit_events', ['event' => 'device.pairing_denied', 'user_id' => $this->ana->id]);
        $this->assertProblem($this->poll($refused->deviceCode), 403, 'access_denied');

        $late     = $this->start();
        $approved = $this->start();
        $this->assertTrue(service('pairing')->decide($this->ana, $approved->userCode, true, self::ADDRESS));

        $this->travel(601);

        $this->assertProblem($this->poll($late->deviceCode), 410, 'expired');
        $this->assertProblem($this->poll($approved->deviceCode), 410, 'expired');
        $this->signInAna();
        $this->assertNull(service('pairing')->find($late->userCode, self::ADDRESS));
        $this->assertFalse(service('pairing')->decide($this->ana, $late->userCode, true, self::ADDRESS));
        $this->assertProblem($this->poll('never-issued'), 410, 'expired');
        $this->assertSame(0, db_connect()->table('devices')->countAllResults());

        // Starting clears what has expired.
        $this->start();
        $this->assertSame(1, db_connect()->table('device_pairings')->countAllResults());
    }

    public function testAnApprovalEndsWithTheSessionsOfTheAccount(): void
    {
        $pairing = $this->start();
        $this->assertTrue(service('pairing')->decide($this->ana, $pairing->userCode, true, self::ADDRESS));
        service('signIn')->revokeSessions((int) $this->ana->id);
        $this->travel(5);

        $this->assertProblem($this->poll($pairing->deviceCode), 403, 'access_denied');
        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
    }

    public function testAnApprovalByADisabledAccountGivesNothing(): void
    {
        $admin   = $this->createAccount('boss', AccountService::ROLE_ADMIN);
        $pairing = $this->start();
        $this->assertTrue(service('pairing')->decide($this->ana, $pairing->userCode, true, self::ADDRESS));
        service('accounts')->disable((int) $admin->id, (int) $this->ana->id);
        $this->freshServices();

        $this->assertProblem($this->poll($pairing->deviceCode), 403, 'access_denied');
        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
    }

    public function testUserCodeIsForgiving(): void
    {
        $pairing = $this->start();
        $plain   = str_replace('-', '', $pairing->userCode);
        $this->signInAna();

        foreach (
            [
            $pairing->userCode,
            $plain,
            strtolower($pairing->userCode),
            ' ' . strtolower(substr($plain, 0, 4)) . ' ' . substr($plain, 4) . ' ',
            ] as $typed
        ) {
            $this->assertSame(['name' => 'Living room', 'platform' => 'webos'], service('pairing')->find($typed, self::ADDRESS), $typed);
        }

        $this->assertTrue(service('pairing')->decide($this->ana, strtolower($plain), true, self::ADDRESS));
    }

    public function testWrongUserCodesAreLimitedPerAccount(): void
    {
        $pairing = $this->start();
        // As on the web page, where the account is signed in.
        $this->signInAna();

        // Looking a code up and deciding it count together.
        for ($i = 0; $i < 5; $i++) {
            $this->assertNull(service('pairing')->find('BBBB-BBBB', self::ADDRESS));
            $this->assertFalse(service('pairing')->decide($this->ana, 'BBBB-BBBB', true, self::ADDRESS));
        }

        // The right code is refused too, or guessing could go on.
        $this->assertSame('too_many_attempts', $this->refusal(fn () => service('pairing')->find($pairing->userCode, self::ADDRESS)));
        $this->assertSame('too_many_attempts', $this->refusal(
            fn () => service('pairing')->decide($this->ana, $pairing->userCode, true, self::ADDRESS),
        ));

        // Another account is not held back.
        $this->assertTrue(service('pairing')->decide($this->createAccount('bob'), $pairing->userCode, true, self::ADDRESS));

        $this->travel(301);
        $this->assertFalse(service('pairing')->decide($this->ana, 'BBBB-BBBB', true, self::ADDRESS));
    }

    public function testNothingIsLookedUpWithoutASignedInAccount(): void
    {
        $pairing = $this->start();

        // Misses of nobody would not be counted, so guessing would have no end.
        $this->assertNull(service('pairing')->find($pairing->userCode, self::ADDRESS));

        $this->signInAna();
        $this->assertNotNull(service('pairing')->find($pairing->userCode, self::ADDRESS));
    }

    public function testACodeThatExpiresWhileItIsDecidedIsNotDecided(): void
    {
        $pairing = $this->start();

        $decided = $this->expiringAfterRead('user_code_hash', fn (): bool => service('pairing')
            ->decide($this->ana, $pairing->userCode, true, self::ADDRESS));

        $this->assertFalse($decided);
        $this->seeInDatabase('device_pairings', ['status' => 'pending']);
        $this->dontSeeInDatabase('audit_events', ['event' => 'device.pairing_approved']);
    }

    public function testACodeThatExpiresWhileItIsRedeemedGivesNothing(): void
    {
        $pairing = $this->start();
        $this->assertTrue(service('pairing')->decide($this->ana, $pairing->userCode, true, self::ADDRESS));

        $result = $this->expiringAfterRead('device_code_hash', fn (): IssuedDevice|PairingState => service('pairing')
            ->redeem($pairing->deviceCode, self::ADDRESS));

        $this->assertSame(PairingState::Expired, $result);
        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
    }

    public function testOnlyTheTwoPostRoutesAreOpen(): void
    {
        // Routes someone might add later on the same paths need an account.
        $this->withRoutes([
            ['GET', 'api/v1/devices/pair', static fn (): string => 'open'],
            ['DELETE', 'api/v1/devices/pair/token', static fn (): string => 'open'],
        ]);

        $this->assertProblem($this->anonymous('GET', 'api/v1/devices/pair'), 401, 'unauthenticated');
        $this->assertProblem($this->anonymous('DELETE', 'api/v1/devices/pair/token'), 401, 'unauthenticated');
    }

    public function testCodesAreStoredHashed(): void
    {
        $pairing = $this->start();
        $plain   = str_replace('-', '', $pairing->userCode);
        $row     = db_connect()->table('device_pairings')->get()->getRowArray();

        $this->assertSame(hash('sha256', $pairing->deviceCode), $row['device_code_hash']);
        $this->assertSame(hash('sha256', $plain), $row['user_code_hash']);

        service('pairing')->decide($this->ana, $pairing->userCode, true, self::ADDRESS);
        $stored = json_encode([
            db_connect()->table('device_pairings')->get()->getResultArray(),
            db_connect()->table('audit_events')->get()->getResultArray(),
        ], JSON_THROW_ON_ERROR);

        foreach ([$pairing->deviceCode, $pairing->userCode, $plain] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function testStartIsRateLimited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->startOverHttp()->assertStatus(201);
        }

        $blocked = $this->startOverHttp();
        $this->assertProblem($blocked, 429, 'too_many_attempts');
        $this->assertGreaterThan(0, (int) $blocked->response()->getHeaderLine('Retry-After'));

        // No more than MAX_LIVE live pairings, from however many addresses.
        for ($i = 10; $i < PairingService::MAX_LIVE; $i++) {
            service('pairing')->start('TV', 'webos', '10.1.0.' . intdiv($i, 10));
        }

        $this->assertSame('too_many_attempts', $this->refusal(fn () => service('pairing')->start('TV', 'webos', '10.2.0.1')));
        $this->assertSame(PairingService::MAX_LIVE, db_connect()->table('device_pairings')->countAllResults());

        $this->travel(601);
        service('pairing')->start('TV', 'webos', '10.2.0.1');
        $this->assertSame(1, db_connect()->table('device_pairings')->countAllResults());
    }

    public function testStartRefusesABadDevice(): void
    {
        $this->assertProblem($this->startOverHttp(['name' => ' ', 'platform' => 'webos']), 422, 'validation_failed');

        // Invisible, reordering, private and unassigned characters would let a name pass for another.
        foreach (["TV\u{202E}", "T\u{200B}V", "TV\u{E000}", "TV\u{0378}", "TV\u{0007}"] as $name) {
            $this->assertProblem($this->startOverHttp(['name' => $name, 'platform' => 'webos']), 422, 'validation_failed');
        }

        $this->assertProblem($this->startOverHttp(['name' => 'TV', 'platform' => 'windows']), 422, 'validation_failed');
        $this->assertSame(0, db_connect()->table('device_pairings')->countAllResults());
    }

    public function testPollingIsRateLimited(): void
    {
        // The clock stands still: every second gives two polls back.
        $this->travel(0);
        $pairing = $this->start();

        for ($i = 0; $i < 120; $i++) {
            $this->assertSame(PairingState::Pending, service('pairing')->redeem($pairing->deviceCode, '0.0.0.0'));
        }

        $this->assertProblem($this->poll($pairing->deviceCode), 429, 'too_many_attempts');
    }

    public function testPairingNeedsNoSessionAndNoCsrf(): void
    {
        $started = $this->startOverHttp();

        $started->assertStatus(201);
        $this->assertSame([], $started->response()->getCookies());
        $this->assertSame([], $this->tokenSession);

        $waiting = $this->poll($this->json($started)['device_code']);
        $waiting->assertStatus(202);
        $this->assertSame([], $waiting->response()->getCookies());
        $this->assertSame([], $this->tokenSession);

        // Nor from a signed-in browser without a CSRF token, nor with a dead token.
        $this->actingAs($this->ana);
        $this->headers     = ['Content-Type' => 'application/json', 'Authorization' => 'Bearer nonsense'];
        $this->requestBody = json_encode(['name' => 'TV', 'platform' => 'webos'], JSON_THROW_ON_ERROR);
        $this->send('POST', 'api/v1/devices/pair')->assertStatus(201);

        // Only these methods are open.
        $this->assertProblem($this->anonymous('GET', 'api/v1/devices'), 401, 'unauthenticated');
    }

    /** Signs the account in as on the web page that looks codes up. */
    private function signInAna(): void
    {
        service('signIn')->signIn('ana', self::PASSWORD, self::ADDRESS);
    }

    /**
     * Runs an action whose pairing expires right after it has been read.
     *
     * @param string $column the column the reading query looks the pairing up by
     */
    private function expiringAfterRead(string $column, callable $action): mixed
    {
        $expire = static function (object $query) use ($column): void {
            if (str_starts_with($query->getQuery(), 'SELECT') && str_contains($query->getQuery(), $column)) {
                Time::setTestNow(Time::now()->addSeconds(601));
            }
        };
        Events::on('DBQuery', $expire);

        try {
            return $action();
        } finally {
            Events::removeListener('DBQuery', $expire);
        }
    }

    private function start(): Pairing
    {
        return service('pairing')->start('Living room', 'webos', self::ADDRESS);
    }

    /**
     * @param array<string, string> $body
     */
    private function startOverHttp(array $body = ['name' => 'Living room', 'platform' => 'webos']): TestResponse
    {
        return $this->anonymous('POST', 'api/v1/devices/pair', $body);
    }

    private function poll(string $deviceCode): TestResponse
    {
        return $this->anonymous('POST', 'api/v1/devices/pair/token', ['device_code' => $deviceCode]);
    }

    private function refusal(callable $action): ?string
    {
        try {
            $action();
        } catch (IdentityException $e) {
            return $e->errorCode;
        }

        return null;
    }
}
