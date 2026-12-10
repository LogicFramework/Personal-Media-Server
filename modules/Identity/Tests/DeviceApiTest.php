<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Shield\Authentication\Authenticators\AccessTokens;
use CodeIgniter\Shield\Config\Auth;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\AuthToken;
use LogicException;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Device;
use Modules\Identity\Services\IssuedDevice;
use Modules\Identity\Tests\Support\DeviceTestCase;

/**
 * Requests that carry a device token (docs/superpowers/specs/2026-12-10-client-api-design.md, section 5).
 *
 * @internal
 */
final class DeviceApiTest extends DeviceTestCase
{
    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ana = $this->createAccount('ana');
    }

    public function testSignInGivesATokenThatReadsMe(): void
    {
        $response = $this->signIn(['name' => 'Ana phone', 'platform' => 'android']);

        $response->assertStatus(201);
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
        $this->assertSame([], $response->response()->getCookies());
        $this->assertSame([], $this->tokenSession);

        $issued = $this->json($response);
        $row    = db_connect()->table('devices')->get()->getRowArray();

        $this->assertIsString($issued['token']);
        $this->assertNotSame('', $issued['token']);
        $this->assertSame(
            ['id' => (int) $row['id'], 'name' => 'Ana phone', 'platform' => 'android', 'scope' => 'full'],
            $issued['device'],
        );
        $this->assertSame(
            ['id' => (int) $this->ana->id, 'username' => 'ana', 'role' => AccountService::ROLE_MEMBER],
            $issued['account'],
        );

        $me = $this->bearer($issued['token'], 'GET', 'api/v1/me');

        $me->assertStatus(200);
        $this->assertSame([], $me->response()->getCookies());
        $this->assertSame([], $this->tokenSession);

        $body = $this->json($me);

        $this->assertSame('full', $body['device']['scope']);
        $this->assertSame($issued['device'], $body['device']);
        $this->assertSame($issued['account'], $body['account']);
        $this->assertNull($body['profile']);
        $this->assertArrayNotHasKey('csrf_token', $body);
    }

    public function testATelevisionSignsInViewOnly(): void
    {
        $response = $this->signIn(['name' => 'Living room', 'platform' => 'webos']);

        $response->assertStatus(201);
        $this->assertSame('view', $this->json($response)['device']['scope']);
    }

    public function testSignInRefusesBadCredentialsAndBadDevices(): void
    {
        $this->assertProblem($this->signIn(['password' => 'wrong-password']), 401, 'invalid_credentials');
        $this->assertProblem($this->signIn(['username' => 'nobody']), 401, 'invalid_credentials');
        $this->assertProblem($this->signIn(['platform' => 'windows']), 422, 'validation_failed');

        $admin = $this->createAccount('boss', AccountService::ROLE_ADMIN);
        service('accounts')->disable((int) $admin->id, (int) $this->ana->id);
        $this->freshServices();
        $this->assertProblem($this->signIn(), 401, 'invalid_credentials');

        $this->assertSame(0, db_connect()->table('devices')->countAllResults());
    }

    public function testSignInIsThrottledLikeTheWeb(): void
    {
        for ($i = 0; $i < config('Identity')->attemptsPerUsername; $i++) {
            $this->assertProblem($this->signIn(['password' => 'wrong-password']), 401, 'invalid_credentials');
        }

        $blocked = $this->signIn(['password' => 'wrong-password']);

        $this->assertProblem($blocked, 429, 'too_many_attempts');
        $this->assertGreaterThan(0, (int) $blocked->response()->getHeaderLine('Retry-After'));
    }

    public function testABadTokenNeverFallsBackToTheSession(): void
    {
        $this->actingAs($this->ana);

        $this->assertProblem(
            $this->api('GET', 'api/v1/me', null, ['Authorization' => 'Bearer nonsense']),
            401,
            'unauthenticated',
        );
        $this->assertProblem(
            $this->api('POST', 'api/v1/profiles', ['name' => 'Kids', 'avatar' => 'fox'], ['Authorization' => 'Bearer nonsense']),
            401,
            'unauthenticated',
        );
        $this->assertSame(0, db_connect()->table('profiles')->countAllResults());

        // The session itself is untouched.
        $this->api('GET', 'api/v1/me')->assertStatus(200);
    }

    public function testBasicAuthorizationKeepsTheCookieSession(): void
    {
        $this->actingAs($this->ana);

        $response = $this->api('GET', 'api/v1/me', null, ['Authorization' => 'Basic eDp5']);

        $response->assertStatus(200);
        $body = $this->json($response);
        $this->assertSame('ana', $body['account']['username']);
        $this->assertArrayHasKey('csrf_token', $body);
        $this->assertArrayNotHasKey('device', $body);
    }

    public function testCookieRequestsStillNeedCsrf(): void
    {
        $this->actingAs($this->ana);
        $this->headers     = ['Content-Type' => 'application/json'];
        $this->requestBody = json_encode(['name' => 'Kids', 'avatar' => 'fox'], JSON_THROW_ON_ERROR);

        $this->assertProblem($this->send('POST', 'api/v1/profiles'), 403, 'csrf_invalid');

        // A token request needs none.
        $token = $this->issue($this->ana)->token;
        $this->bearer($token, 'POST', 'api/v1/profiles', ['name' => 'Kids', 'avatar' => 'fox'])->assertStatus(201);
    }

    public function testAStaleHeaderDoesNotBlockSigningInAgain(): void
    {
        $old = $this->issue($this->ana);
        service('devices')->revoke((int) $this->ana->id, $old->device->id);
        $this->freshServices();

        $response = $this->bearer($old->token, 'POST', 'api/v1/devices', $this->credentials());

        $response->assertStatus(201);
        $this->bearer($this->json($response)['token'], 'GET', 'api/v1/me')->assertStatus(200);
        $this->bearer('nonsense', 'POST', 'api/v1/devices', $this->credentials())->assertStatus(201);
    }

    public function testSelectedProfileBelongsToTheDevice(): void
    {
        $kids   = $this->createProfile($this->ana, 'Kids');
        $own    = $this->createProfile($this->ana, 'Ana', '1234');
        $phone  = $this->issue($this->ana)->token;
        $tablet = $this->issue($this->ana, 'ios', 'Tablet')->token;

        $this->bearer($phone, 'POST', "api/v1/profiles/{$kids->id}/select")->assertStatus(200);
        $this->bearer($tablet, 'POST', "api/v1/profiles/{$own->id}/select", ['pin' => '1234'])->assertStatus(200);
        $this->assertSame([], $this->tokenSession);

        $this->assertSame($kids->id, $this->json($this->bearer($phone, 'GET', 'api/v1/me'))['profile']['id']);
        $this->assertSame($own->id, $this->json($this->bearer($tablet, 'GET', 'api/v1/me'))['profile']['id']);
        $this->bearer($tablet, 'GET', 'api/v1/continue-watching')->assertStatus(200);

        $this->travel(1801);

        $this->assertProblem($this->bearer($tablet, 'GET', 'api/v1/continue-watching'), 403, 'profile_required');
        $this->bearer($phone, 'GET', 'api/v1/continue-watching')->assertStatus(200);
    }

    public function testPasswordConfirmationIsPerDevice(): void
    {
        $phone  = $this->issue($this->ana);
        $tablet = $this->issue($this->ana, 'ios', 'Tablet');

        $this->assertProblem(
            $this->bearer($phone->token, 'POST', 'api/v1/auth/confirm', ['password' => 'wrong-password']),
            403,
            'invalid_password',
        );
        $this->bearer($phone->token, 'POST', 'api/v1/auth/confirm', ['password' => self::PASSWORD])->assertStatus(204);

        $this->assertTrue($this->isConfirmedOn($phone));
        $this->assertFalse($this->isConfirmedOn($tablet));
        $this->assertSame([], $this->tokenSession);
    }

    public function testLogoutRevokesOnlyThisDevice(): void
    {
        $phone  = $this->issue($this->ana);
        $tablet = $this->issue($this->ana, 'ios', 'Tablet');
        $this->actingAs($this->ana);

        $this->bearer($phone->token, 'POST', 'api/v1/auth/logout')->assertStatus(204);

        $this->assertProblem($this->bearer($phone->token, 'GET', 'api/v1/me'), 401, 'unauthenticated');
        $this->bearer($tablet->token, 'GET', 'api/v1/me')->assertStatus(200);
        $this->api('GET', 'api/v1/me')->assertStatus(200);
        $this->dontSeeInDatabase('devices', ['id' => $phone->device->id]);
        $this->seeInDatabase('audit_events', ['event' => 'device.revoked', 'user_id' => $this->ana->id]);
    }

    public function testHtmlPagesDoNotAcceptTokens(): void
    {
        $token = $this->issue($this->ana)->token;

        $response = $this->bearer($token, 'GET', 'account');

        $response->assertRedirect();
        $this->assertStringEndsWith('/login', $response->getRedirectUrl());
    }

    public function testDevicesAreListedAndRevokedWithinTheAccount(): void
    {
        $phone   = $this->issue($this->ana);
        $tablet  = $this->issue($this->ana, 'ios', 'Tablet');
        $foreign = $this->issue($this->createAccount('bob'));

        $response = $this->bearer($phone->token, 'GET', 'api/v1/devices');

        $response->assertStatus(200);
        $body = $this->json($response);
        $this->assertSame(['page' => 1, 'per_page' => 2, 'total' => 2], $body['meta']);
        $this->assertSame([$phone->device->id, $tablet->device->id], array_column($body['data'], 'id'));
        $this->assertSame([true, false], array_column($body['data'], 'current'));
        $this->assertSame(
            ['id', 'name', 'platform', 'scope', 'created_at', 'last_used_at', 'current'],
            array_keys($body['data'][1]),
        );
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $body['data'][1]['created_at']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $body['data'][1]['last_used_at']);

        $this->assertProblem($this->bearer($phone->token, 'DELETE', "api/v1/devices/{$foreign->device->id}"), 404, 'not_found');
        $this->bearer($foreign->token, 'GET', 'api/v1/me')->assertStatus(200);

        $this->bearer($phone->token, 'DELETE', "api/v1/devices/{$tablet->device->id}")->assertStatus(204);
        $this->assertProblem($this->bearer($tablet->token, 'GET', 'api/v1/me'), 401, 'unauthenticated');

        // The browser sees the same list, with no current device.
        $this->actingAs($this->ana);
        $this->assertSame([false], array_column($this->json($this->api('GET', 'api/v1/devices'))['data'], 'current'));
        $this->assertProblem($this->anonymous('GET', 'api/v1/devices'), 401, 'unauthenticated');
    }

    public function testAStaleRequestDoesNotRestoreTheProfileSelectedBefore(): void
    {
        $own   = $this->createProfile($this->ana, 'Ana', '1234');
        $kids  = $this->createProfile($this->ana, 'Kids');
        $token = $this->issue($this->ana)->token;

        $this->bearer($token, 'POST', "api/v1/profiles/{$own->id}/select", ['pin' => '1234'])->assertStatus(200);
        $stale = $this->startRequest($token);
        $this->bearer($token, 'POST', "api/v1/profiles/{$kids->id}/select")->assertStatus(200);

        $this->finishRequest($stale);

        $this->assertSame($kids->id, $this->json($this->bearer($token, 'GET', 'api/v1/me'))['profile']['id']);
    }

    public function testAStaleRequestDoesNotWipeAPasswordConfirmation(): void
    {
        $own    = $this->createProfile($this->ana, 'Ana', '1234');
        $issued = $this->issue($this->ana);
        $token  = $issued->token;

        $this->bearer($token, 'POST', "api/v1/profiles/{$own->id}/select", ['pin' => '1234'])->assertStatus(200);
        $this->travel(1700);
        $stale = $this->startRequest($token);
        $this->bearer($token, 'POST', 'api/v1/auth/confirm', ['password' => self::PASSWORD])->assertStatus(204);
        $this->travel(101);
        // The PIN profile has been idle too long: this request locks it again.
        $this->assertProblem($this->bearer($token, 'GET', 'api/v1/continue-watching'), 403, 'profile_required');

        $this->finishRequest($stale);

        $this->assertNull($this->json($this->bearer($token, 'GET', 'api/v1/me'))['profile']);
        $this->assertTrue($this->isConfirmedOn($issued));
    }

    public function testAnyBearerSchemeIsATokenRequest(): void
    {
        $this->actingAs($this->ana);

        foreach (['Bearer', 'Bearer ', "Bearer\tnonsense", 'bearer nonsense'] as $header) {
            $this->assertProblem($this->api('GET', 'api/v1/me', null, ['Authorization' => $header]), 401, 'unauthenticated');
        }

        $token = $this->issue($this->ana)->token;
        $this->api('GET', 'api/v1/me', null, ['Authorization' => "Bearer\t" . $token])->assertStatus(200);
    }

    public function testADeviceRequestCannotSwitchToTheSessionAuthenticator(): void
    {
        $this->replay($this->startRequest($this->issue($this->ana)->token));

        try {
            service('signIn')->verifyCredentials('ana', self::PASSWORD, '10.0.0.7');
            $this->fail('The session authenticator was used for a device.');
        } catch (LogicException) {
        }

        $this->assertInstanceOf(AccessTokens::class, auth()->getAuthenticator());
        $this->assertSame((int) $this->ana->id, (int) auth()->user()->id);
    }

    public function testAFailedTokenIsNotRecorded(): void
    {
        $this->assertSame(Auth::RECORD_LOGIN_ATTEMPT_NONE, config(AuthToken::class)->recordLoginAttempt);

        $this->bearer('nonsense-token', 'GET', 'api/v1/me')->assertStatus(401);
        auth('tokens')->getAuthenticator()->attempt(['token' => 'nonsense-token']);

        $this->assertSame(0, db_connect()->table('auth_token_logins')->countAllResults());
    }

    /**
     * Authenticates like the device filter, as a request that then waits.
     *
     * @return array{0: User, 1: Device}
     */
    private function startRequest(string $token): array
    {
        $this->freshServices();
        $signedIn = service('devices')->authenticate($token);
        $this->assertNotNull($signedIn);

        return $signedIn;
    }

    /**
     * Continues a waiting request through the profile filter.
     *
     * @param array{0: User, 1: Device} $request
     */
    private function finishRequest(array $request): void
    {
        $this->replay($request);
        service('activeProfile')->current($request[0]);
    }

    /**
     * @param array{0: User, 1: Device} $request
     */
    private function replay(array $request): void
    {
        $this->freshServices();
        service('clientContext')->useDevice($request[1]);
        auth()->setAuthenticator('tokens')->getAuthenticator()->login($request[0]);
    }

    /**
     * @param array<string, string> $fields replacing the defaults
     */
    private function signIn(array $fields = []): TestResponse
    {
        return $this->anonymous('POST', 'api/v1/devices', $fields + $this->credentials());
    }

    /**
     * @return array<string, string>
     */
    private function credentials(): array
    {
        return ['username' => 'ana', 'password' => self::PASSWORD, 'name' => 'Phone', 'platform' => 'android'];
    }

    private function isConfirmedOn(IssuedDevice $issued): bool
    {
        $this->freshServices();

        foreach (service('devices')->forAccount((int) $this->ana->id) as $device) {
            if ($device->id === $issued->device->id) {
                service('clientContext')->useDevice($device);

                return service('signIn')->isPasswordRecentlyConfirmed();
            }
        }

        $this->fail('The device is gone.');
    }

    private function assertProblem(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $this->json($response)['code']);
    }
}
