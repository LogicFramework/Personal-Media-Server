<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use Modules\Identity\Config\Identity;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\AttemptThrottle;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * @internal
 */
final class SignInTest extends IdentityTestCase
{
    public function testSignInPageShowsNoCatalogOrAccountInformation(): void
    {
        $this->createAccount('zebediah');

        $response = $this->visit('login');

        $response->assertStatus(200);
        $response->assertSee('Sign in');
        $response->assertDontSee('zebediah');
    }

    public function testAnAdministratorsPasswordSignsInAndSignOutEndsTheSession(): void
    {
        $this->createAccount('boss', AccountService::ROLE_ADMIN);

        $response = $this->submit('login/password', ['username' => 'Boss', 'password' => self::PASSWORD]);

        $this->assertSame(site_url('/'), $response->getRedirectUrl());
        $this->visit('account')->assertStatus(200);
        $this->seeInDatabase('auth_logins', ['identifier' => 'boss', 'success' => 1]);

        $this->submit('logout');

        $this->assertStringEndsWith('/login', (string) $this->visit('account')->getRedirectUrl());
    }

    public function testAMemberCannotSignInWithAPassword(): void
    {
        $this->createAccount('member');

        $response = $this->submit('login/password', ['username' => 'member', 'password' => self::PASSWORD]);

        $this->assertStringEndsWith('/login/password', (string) $response->getRedirectUrl());
        $this->assertNotSame('', $this->session['error'] ?? '');
        $this->assertStringEndsWith('/login', (string) $this->visit('account')->getRedirectUrl());

        $api = $this->api('POST', 'api/v1/auth/login', ['username' => 'member', 'password' => self::PASSWORD]);
        $this->assertSame(403, $api->response()->getStatusCode());
        $this->assertSame('password_not_allowed', $this->json($api)['code']);
    }

    public function testWrongPasswordAndUnknownUserLookTheSame(): void
    {
        $this->createAccount('member');

        $wrong = $this->json($this->api('POST', 'api/v1/auth/login', ['username' => 'member', 'password' => 'wrong-password']));
        $this->session = [];
        $unknown = $this->json($this->api('POST', 'api/v1/auth/login', ['username' => 'nobody', 'password' => 'wrong-password']));

        $this->assertSame($wrong, $unknown);
        $this->assertSame('invalid_credentials', $wrong['code']);
        $this->seeInDatabase('auth_logins', ['identifier' => 'member', 'success' => 0]);
    }

    public function testAFailedSignInNeverStoresThePassword(): void
    {
        $this->submit('login/password', ['username' => 'member', 'password' => 'do-not-keep-this']);

        $this->assertStringNotContainsString('do-not-keep-this', serialize($this->session));
    }

    public function testSignInIsThrottledPerUsername(): void
    {
        $this->createAccount('member', AccountService::ROLE_ADMIN);

        for ($i = 0; $i < config('Identity')->attemptsPerUsername; $i++) {
            $this->api('POST', 'api/v1/auth/login', ['username' => 'member', 'password' => 'wrong-password'])->assertStatus(401);
        }

        $blocked = $this->api('POST', 'api/v1/auth/login', ['username' => 'MEMBER', 'password' => self::PASSWORD]);

        $blocked->assertStatus(429);
        $this->assertGreaterThan(0, (int) $blocked->response()->getHeaderLine('Retry-After'));
    }

    public function testSignInIsThrottledPerAddressAcrossUsernames(): void
    {
        for ($i = 0; $i < config('Identity')->attemptsPerAddress; $i++) {
            $this->api('POST', 'api/v1/auth/login', ['username' => "guess{$i}", 'password' => 'wrong-password'])->assertStatus(401);
        }

        $this->api('POST', 'api/v1/auth/login', ['username' => 'another', 'password' => 'wrong-password'])->assertStatus(429);
    }

    public function testApiSignInReturnsTheAccountWithoutSecrets(): void
    {
        $this->createAccount('boss', AccountService::ROLE_ADMIN);

        $response = $this->api('POST', 'api/v1/auth/login', ['username' => 'boss', 'password' => self::PASSWORD]);

        $response->assertStatus(200);
        $body = $this->json($response);
        $this->assertSame(['username' => 'boss', 'role' => 'admin'], array_intersect_key($body['account'], ['username' => 0, 'role' => 0]));
        $this->assertArrayHasKey('identity', $body);
        $this->assertArrayNotHasKey('profile', $body);
        $this->assertStringNotContainsString('argon', (string) $response->response()->getBody());

        $this->api('POST', 'api/v1/auth/logout')->assertStatus(204);
        $this->visit('api/v1/me')->assertStatus(401);
    }

    public function testAnIdleSessionExpires(): void
    {
        $this->actingAs($this->createAccount('member'));

        $this->travel(config('Identity')->sessionIdleSeconds + 1);

        $this->visit('api/v1/me')->assertStatus(401);
    }

    public function testASessionExpiresAbsolutelyEvenWhenUsed(): void
    {
        $this->actingAs($this->createAccount('member'));
        $config = config('Identity');
        $step   = $config->sessionIdleSeconds - 60;

        for ($age = $step; $age < $config->sessionAbsoluteSeconds; $age += $step) {
            $this->travel($step);
            $this->visit('api/v1/me')->assertStatus(200);
        }

        $this->travel($step);
        $this->visit('api/v1/me')->assertStatus(401);
    }

    public function testPasswordsAreStoredAsArgon2id(): void
    {
        $account = $this->createAccount('member');

        $this->assertStringStartsWith('$argon2id$', (string) $account->getPasswordHash());
        $this->assertFalse(service('passwords')->needsRehash(config('Auth')->dummyPasswordHash));
    }

    public function testAStrangerAtAnotherAddressDoesNotLockTheOwnerOut(): void
    {
        $throttle = $this->throttle();

        for ($i = 0; $i < config('Identity')->attemptsPerUsername; $i++) {
            $throttle->hit('member', '203.0.113.9');
        }

        $this->assertRefusedAttempt($throttle, 'member', '203.0.113.9');
        // Refused guesses use nothing up, so the owner still gets in.
        $throttle->hit('member', '192.0.2.10');
    }

    public function testManyAddressesTogetherStillMeetACeiling(): void
    {
        $throttle = $this->throttle();
        $config   = config('Identity');

        for ($i = 0; $i < $config->attemptsPerUsernameGlobal; $i++) {
            $throttle->hit('member', '198.51.100.' . intdiv($i, $config->attemptsPerUsername));
        }

        $this->assertRefusedAttempt($throttle, 'member', '192.0.2.200');
    }

    private function throttle(): AttemptThrottle
    {
        return new AttemptThrottle(service('throttler'), config(Identity::class));
    }

    private function assertRefusedAttempt(AttemptThrottle $throttle, string $username, string $address): void
    {
        try {
            $throttle->hit($username, $address);
            $this->fail('The attempt should be refused.');
        } catch (IdentityException $e) {
            $this->assertSame('too_many_attempts', $e->errorCode);
        }
    }
}
