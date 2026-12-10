<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use Modules\Identity\Config\Identity;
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

    public function testCorrectPasswordSignsInAndSignOutEndsTheSession(): void
    {
        $this->createAccount('member');

        $response = $this->submit('login', ['username' => 'Member', 'password' => self::PASSWORD]);

        $this->assertStringEndsWith('/profiles', (string) $response->getRedirectUrl());
        $this->visit('profiles')->assertStatus(200);
        $this->seeInDatabase('auth_logins', ['identifier' => 'member', 'success' => 1]);

        $this->submit('logout');

        $this->assertStringEndsWith('/login', (string) $this->visit('profiles')->getRedirectUrl());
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
        $this->submit('login', ['username' => 'member', 'password' => 'do-not-keep-this']);

        $this->assertStringNotContainsString('do-not-keep-this', serialize($this->session));
    }

    public function testSignInIsThrottledPerUsername(): void
    {
        $this->createAccount('member');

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
        $this->createAccount('member');

        $response = $this->api('POST', 'api/v1/auth/login', ['username' => 'member', 'password' => self::PASSWORD]);

        $response->assertStatus(200);
        $body = $this->json($response);
        $this->assertSame(['username' => 'member', 'role' => 'member'], array_diff_key($body['account'], ['id' => 0]));
        $this->assertNull($body['profile']);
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
