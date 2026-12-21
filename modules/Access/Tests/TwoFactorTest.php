<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\StreamFilterTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Access\Controllers\LoginController;
use Modules\Access\Tests\Support\AccessTestCase;
use Modules\Access\Tests\Support\MiniSchema;
use Modules\Identity\Services\Totp;
use Modules\Identity\Services\TwoFactor;

/**
 * Two-factor sign-in for administrators (ACC-03): enrolment, every sign-in path asking for the
 * second factor once it is on (and none asking while it is off), codes used once, the window,
 * recovery codes, lockout and limits, turning it off by the account, another administrator and the
 * command line, and the API challenge of the mobile contract.
 *
 * @internal
 */
final class TwoFactorTest extends AccessTestCase
{
    use StreamFilterTrait;

    private const NOW = '2026-12-21 12:00:10';

    protected function setUp(): void
    {
        parent::setUp();

        Time::setTestNow(self::NOW, 'UTC');
    }

    // Enrolment and the account page

    public function testAnAdministratorTurnsItOnWithACodeAndThePassword(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->submit('account/two-factor/setup')->assertRedirectTo(site_url('account/two-factor'));
        $page = $this->visit('account/two-factor');
        $page->assertStatus(200);
        $body    = (string) $page->response()->getBody();
        $pending = service('twoFactor')->pendingEnrolment($admin);
        $this->assertNotNull($pending);
        $this->assertStringContainsString(substr($pending['secret'], 0, 4), $body);
        $this->assertStringContainsString('data:image/svg+xml;base64,', html_entity_decode($body, ENT_QUOTES | ENT_HTML5));
        $this->assertStringContainsString('no-store', $page->response()->getHeaderLine('Cache-Control'));
        $secret = Totp::base32Decode($pending['secret']);

        // A wrong password or a wrong code leaves it off.
        $this->submit('account/two-factor/enable', ['code' => $this->totp($secret), 'password' => 'wrong-password']);
        $this->submit('account/two-factor/enable', ['code' => $this->wrong($secret), 'password' => self::PASSWORD]);
        $this->assertFalse(service('twoFactor')->isEnabled((int) $admin->id));

        $done = $this->submit('account/two-factor/enable', ['code' => $this->totp($secret), 'password' => self::PASSWORD]);
        $done->assertStatus(200);
        $this->assertStringContainsString('no-store', $done->response()->getHeaderLine('Cache-Control'));
        preg_match_all('#<li class="col">([a-z2-9]{5}-[a-z2-9]{5})</li>#', (string) $done->response()->getBody(), $m);
        $this->assertCount(TwoFactor::RECOVERY_CODES, array_unique($m[1]));

        $this->assertTrue(service('twoFactor')->isEnabled((int) $admin->id));
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.enabled', 'user_id' => $admin->id]);

        // Only keyed hashes and a sealed secret are stored.
        $stored = json_encode([$this->db->table('two_factor_recovery_codes')->get()->getResultArray(), $this->db->table('two_factor_accounts')->get()->getResultArray()]);
        $this->assertStringNotContainsString(str_replace('-', '', $m[1][0]), (string) $stored);
        $this->assertStringNotContainsString($m[1][0], (string) $stored);
        $this->assertStringNotContainsString($pending['secret'], (string) $stored);

        // The account's own session stays signed in.
        $this->visit('account')->assertStatus(200);
    }

    public function testAMemberCannotTurnItOn(): void
    {
        $member = $this->member();
        $this->actingAs($member);

        $this->submit('account/two-factor/setup')->assertRedirectTo(site_url('account'));
        $this->assertNull(service('twoFactor')->pendingEnrolment($member));
        $this->assertStringNotContainsString('/account/two-factor/setup', (string) $this->visit('account')->response()->getBody());
    }

    public function testTurningItOffAndNewRecoveryCodesNeedThePassword(): void
    {
        $admin = $this->admin();
        [, $codes] = $this->enable($admin);
        $this->actingAs($admin);

        $this->submit('account/two-factor/recovery-codes', ['password' => 'wrong-password']);
        $this->submit('account/two-factor/disable', ['password' => '']);
        $this->assertTrue(service('twoFactor')->isEnabled((int) $admin->id));

        $renewed = $this->submit('account/two-factor/recovery-codes', ['password' => self::PASSWORD]);
        $renewed->assertStatus(200);
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.recovery_codes_renewed', 'user_id' => $admin->id]);

        // An old code no longer works.
        $this->session = [];
        $challenge     = $this->challengeFor('app');
        $this->assertProblem($this->secondStep($challenge, $codes[0]), 422, 'two_factor_invalid');

        $this->actingAs($admin);
        $this->submit('account/two-factor/disable', ['password' => self::PASSWORD])->assertRedirectTo(site_url('account'));
        $this->assertFalse(service('twoFactor')->isEnabled((int) $admin->id));
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.disabled', 'user_id' => $admin->id]);
        $this->assertSame(0, $this->db->table('two_factor_recovery_codes')->countAllResults());
    }

    // Every sign-in path

    public function testBrowserPasswordSignInAsksForTheCode(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        $this->submit('login/password', ['username' => 'boss', 'password' => self::PASSWORD])->assertRedirectTo(site_url('login/two-factor'));
        $this->assertSignedOut();

        // Not signed in yet: pages that connect apps and televisions still send to the sign-in.
        $this->assertStringEndsWith('/login', (string) $this->visit('app-signin')->getRedirectUrl());
        $this->assertStringEndsWith('/login', (string) $this->visit('pair')->getRedirectUrl());
        $this->assertStringEndsWith('/login', (string) $this->visit('account')->getRedirectUrl());

        $this->visit('login/two-factor')->assertStatus(200);
        $this->submit('login/two-factor', ['code' => $this->wrong($secret)])->assertRedirectTo(site_url('login/two-factor'));
        $this->assertSignedOut();

        // The television code page visited while signed out is where the sign-in continues.
        $this->submit('login/two-factor', ['code' => $this->totp($secret)])->assertRedirectTo(site_url('pair'));
        $this->assertSame((int) $admin->id, (int) $this->session['user']['id']);
        $this->assertArrayNotHasKey(LoginController::TWO_FACTOR, $this->session);
        $this->visit('account')->assertStatus(200);
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.passed', 'user_id' => $admin->id]);
    }

    public function testWithoutTwoFactorThePasswordSignsInDirectly(): void
    {
        $this->admin();

        $this->submit('login/password', ['username' => 'boss', 'password' => self::PASSWORD])->assertRedirectTo(site_url('/'));
        $this->assertArrayHasKey('user', $this->session);
        $this->assertSame(0, $this->db->table('two_factor_challenges')->countAllResults());
    }

    public function testBrowserEmailCodeSignInAsksForTheCode(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        $this->submit('login', ['email' => 'boss@example.test'])->assertRedirectTo(site_url('login/code'));
        $this->submit('login/code', ['code' => (string) $this->mail->lastCode('boss@example.test')])->assertRedirectTo(site_url('login/two-factor'));
        $this->assertSignedOut();

        $this->submit('login/two-factor', ['code' => $this->totp($secret)])->assertRedirectTo(site_url('/'));
        $this->assertArrayHasKey('user', $this->session);
    }

    public function testHostRecoveryStillAsksForTheCode(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);
        $url   = service('recovery')->issue('boss');
        $token = substr($url, strrpos($url, '/') + 1);

        $this->submit('recover/' . $token)->assertRedirectTo(site_url('login/two-factor'));
        $this->assertSignedOut();

        $this->submit('login/two-factor', ['code' => $this->totp($secret)])->assertRedirectTo(site_url('/'));
        $this->assertArrayHasKey('user', $this->session);
    }

    public function testApiPasswordSignInOfAnAppGetsAChallengeThenCredentials(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);
        $schema   = new MiniSchema(ROOTPATH . 'docs/contracts/mobile-v2');

        $first = $this->api('POST', 'api/v1/auth/password', ['username' => 'boss', 'password' => self::PASSWORD, 'client' => ['kind' => 'app', 'name' => 'Pixel', 'platform' => 'android']]);
        $this->assertProblem($first, 401, 'two_factor_required');
        $body = $this->json($first);
        $this->assertSame([], $schema->check('two-factor-challenge.json', $body));
        $this->assertSame(['totp', 'recovery_code'], $body['methods']);
        $this->assertSame(TwoFactor::CHALLENGE_TTL, $body['expires_in']);
        $this->assertSame(0, $this->db->table('devices')->countAllResults());

        $wrong = $this->secondStep($body['challenge_token'], $this->wrong($secret));
        $this->assertProblem($wrong, 422, 'two_factor_invalid');
        $this->assertSame(TwoFactor::MAX_GUESSES - 1, $this->json($wrong)['attempts_left']);

        $done = $this->secondStep($body['challenge_token'], $this->totp($secret));
        $done->assertStatus(200);
        $credentials = $this->json($done);
        $this->assertSame([], $schema->check('credentials.json', $credentials));
        $this->assertSame('Pixel', $credentials['device']['name']);
        $this->assertStringContainsString('no-store', $done->response()->getHeaderLine('Cache-Control'));

        // The challenge is spent.
        $this->assertProblem($this->secondStep($body['challenge_token'], $this->totp($secret, 1)), 410, 'two_factor_expired');
    }

    public function testApiEmailCodeSignInAsksForTheCode(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        $start  = $this->json($this->api('POST', 'api/v1/auth/code/start', ['email' => 'boss@example.test', 'client' => ['kind' => 'app', 'name' => 'Pixel', 'platform' => 'android']]));
        $verify = $this->api('POST', 'api/v1/auth/code/verify', ['transaction_id' => $start['transaction_id'], 'code' => (string) $this->mail->lastCode('boss@example.test')]);
        $this->assertProblem($verify, 401, 'two_factor_required');

        $done = $this->secondStep($this->json($verify)['challenge_token'], $this->totp($secret));
        $done->assertStatus(200);
        $this->assertArrayHasKey('refresh_token', $this->json($done));
    }

    public function testApiBrowserSignInAsksForTheCode(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        $first = $this->api('POST', 'api/v1/auth/login', ['username' => 'boss', 'password' => self::PASSWORD]);
        $this->assertProblem($first, 401, 'two_factor_required');
        $this->assertSignedOut();

        $done = $this->secondStep($this->json($first)['challenge_token'], $this->totp($secret));
        $done->assertStatus(200);
        $this->assertArrayHasKey('csrf_token', $this->json($done));
        $this->assertSame((int) $admin->id, (int) $this->session['user']['id']);
    }

    public function testRevisionOneDeviceSignInAsksForTheCode(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        $first = $this->api('POST', 'api/v1/devices', ['username' => 'boss', 'password' => self::PASSWORD, 'name' => 'Tablet', 'platform' => 'android']);
        $this->assertProblem($first, 401, 'two_factor_required');
        $this->assertSame(0, $this->db->table('devices')->countAllResults());

        $done = $this->secondStep($this->json($first)['challenge_token'], $this->totp($secret));
        $done->assertStatus(201);
        $body = $this->json($done);
        $this->assertNotEmpty($body['token']);
        $this->assertSame(['id' => (int) $admin->id, 'username' => 'boss', 'role' => 'admin'], $body['account']);
        $this->assertSame('full', $body['device']['scope']);
    }

    public function testRevisionOneDeviceSignInIsUnchangedWithoutTwoFactor(): void
    {
        $this->admin();

        $response = $this->api('POST', 'api/v1/devices', ['username' => 'boss', 'password' => self::PASSWORD, 'name' => 'Tablet', 'platform' => 'android']);

        $response->assertStatus(201);
        $this->assertNotEmpty($this->json($response)['token']);
    }

    public function testExistingDeviceTokensStayValid(): void
    {
        $admin  = $this->admin();
        $issued = $this->issue($admin);
        $this->enable($admin);

        $this->bearer($issued->token, 'GET', 'api/v1/me')->assertStatus(200);
    }

    // Codes, recovery codes and limits

    public function testACodeWorksOnceAndOnlyWithinOneStep(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        $code = $this->totp($secret);
        $this->secondStep($this->challengeFor('app'), $code)->assertStatus(200);

        // The same code, or one of an earlier step, never again.
        $this->assertProblem($this->secondStep($this->challengeFor('app'), $code), 422, 'two_factor_invalid');
        $this->assertProblem($this->secondStep($this->challengeFor('app'), $this->totp($secret, -1)), 422, 'two_factor_invalid');

        // A clock one step ahead is accepted, two steps are not.
        Time::setTestNow(Time::now()->addSeconds(30));
        $this->assertProblem($this->secondStep($this->challengeFor('app'), $this->totp($secret, 2)), 422, 'two_factor_invalid');
        $this->secondStep($this->challengeFor('app'), $this->totp($secret, 1))->assertStatus(200);
    }

    public function testRecoveryCodesWorkOnceEach(): void
    {
        $admin = $this->admin();
        [, $codes] = $this->enable($admin);

        // Typed in capitals and without the dash works too.
        $this->secondStep($this->challengeFor('app'), strtoupper(str_replace('-', '', $codes[3])))->assertStatus(200);
        $this->assertProblem($this->secondStep($this->challengeFor('app'), $codes[3]), 422, 'two_factor_invalid');
        $this->assertSame(TwoFactor::RECOVERY_CODES - 1, service('twoFactor')->status((int) $admin->id)['recovery_left']);
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.passed', 'user_id' => $admin->id, 'context' => '{"method":"recovery_code"}']);
    }

    public function testFiveWrongCodesLockTheChallenge(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);
        $challenge = $this->challengeFor('app');

        for ($i = 1; $i <= TwoFactor::MAX_GUESSES; $i++) {
            $response = $this->secondStep($challenge, $this->wrong($secret));
            $this->assertProblem($response, 422, 'two_factor_invalid');
            $this->assertSame(TwoFactor::MAX_GUESSES - $i, $this->json($response)['attempts_left']);
        }

        $this->assertProblem($this->secondStep($challenge, $this->totp($secret)), 410, 'two_factor_expired');
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.locked', 'user_id' => $admin->id]);
    }

    public function testAChallengeExpires(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);
        $challenge = $this->challengeFor('app');

        Time::setTestNow(Time::now()->addSeconds(TwoFactor::CHALLENGE_TTL + 1));

        $this->assertProblem($this->secondStep($challenge, $this->totp($secret)), 410, 'two_factor_expired');
        $this->assertProblem($this->secondStep('not-a-challenge', '123456'), 410, 'two_factor_expired');
    }

    public function testCodesAreLimitedPerAccountAcrossChallenges(): void
    {
        $admin = $this->admin();
        [$secret] = $this->enable($admin);

        for ($i = 0; $i < 2; $i++) {
            $challenge = $this->challengeFor('app');

            for ($j = 0; $j < TwoFactor::MAX_GUESSES; $j++) {
                $this->secondStep($challenge, $this->wrong($secret));
            }
        }

        $limited = $this->secondStep($this->challengeFor('app'), $this->totp($secret));
        $this->assertProblem($limited, 429, 'too_many_attempts');
        $this->assertNotSame('', $limited->response()->getHeaderLine('Retry-After'));
    }

    public function testCodesAreLimitedPerAddress(): void
    {
        $this->admin();
        $deputy = $this->admin('deputy', 'deputy@example.test');
        [$secret] = $this->enable($deputy);

        // Twenty guesses at challenges that do not exist use up the address.
        for ($i = 0; $i < 20; $i++) {
            $this->assertProblem($this->secondStep('unknown-' . $i, '000000'), 410, 'two_factor_expired');
        }

        $this->assertProblem($this->secondStep($this->challengeFor('app', 'deputy'), $this->totp($secret)), 429, 'too_many_attempts');
    }

    public function testNoCodeOrSecretIsAudited(): void
    {
        $admin = $this->admin();
        [$secret, $codes] = $this->enable($admin);
        $code = $this->totp($secret);
        $this->secondStep($this->challengeFor('app'), $code)->assertStatus(200);
        $this->secondStep($this->challengeFor('app'), $codes[0])->assertStatus(200);

        $audit = json_encode($this->db->table('audit_events')->get()->getResultArray());
        $this->assertStringNotContainsString($code, (string) $audit);
        $this->assertStringNotContainsString($codes[0], (string) $audit);
        $this->assertStringNotContainsString(Totp::base32Encode($secret), (string) $audit);
    }

    // Turning it off for someone else

    public function testAnAdministratorTurnsItOffForAnotherWithThePassword(): void
    {
        $boss   = $this->admin();
        $deputy = $this->admin('deputy', 'deputy@example.test');
        $this->enable($deputy);
        $this->actingAs($boss);

        $this->assertStringContainsString('/two-factor/disable', (string) $this->visit('admin/users/' . $deputy->id)->response()->getBody());

        $this->submit('admin/users/' . $deputy->id . '/two-factor/disable', ['password' => 'wrong-password']);
        $this->assertTrue(service('twoFactor')->isEnabled((int) $deputy->id));

        $this->submit('admin/users/' . $deputy->id . '/two-factor/disable', ['password' => self::PASSWORD])->assertRedirectTo(site_url('admin/users/' . $deputy->id));
        $this->assertFalse(service('twoFactor')->isEnabled((int) $deputy->id));
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.disabled', 'user_id' => $boss->id]);

        // Now the deputy signs in with the password alone.
        $this->session = [];
        $this->submit('login/password', ['username' => 'deputy', 'password' => self::PASSWORD])->assertRedirectTo(site_url('/'));
    }

    public function testAnAdministratorDoesNotTurnOffTheirOwnFromTheAdministration(): void
    {
        $boss = $this->admin();
        $this->enable($boss);
        $this->actingAs($boss);

        $this->submit('admin/users/' . $boss->id . '/two-factor/disable', ['password' => self::PASSWORD]);

        $this->assertTrue(service('twoFactor')->isEnabled((int) $boss->id));
    }

    public function testTheOperatorTurnsItOffOnTheCommandLine(): void
    {
        $boss = $this->admin();
        [$secret] = $this->enable($boss);
        $challenge = $this->challengeFor('app');

        command('pms:2fa:disable boss@example.test');

        $this->assertStringContainsString('boss', $this->getStreamFilterBuffer());
        $this->assertFalse(service('twoFactor')->isEnabled((int) $boss->id));
        $this->seeInDatabase('audit_events', ['event' => 'two_factor.disabled', 'user_id' => null, 'context' => '{"account":' . $boss->id . ',"by":"cli"}']);

        // A challenge from before is over; signing in again is not asked for a code.
        $this->assertProblem($this->secondStep($challenge, $this->totp($secret)), 410, 'two_factor_expired');
        $this->api('POST', 'api/v1/auth/password', ['username' => 'boss', 'password' => self::PASSWORD, 'client' => ['kind' => 'app', 'name' => 'Pixel', 'platform' => 'android']])->assertStatus(200);

        $this->resetStreamFilterBuffer();
        command('pms:2fa:disable nobody');
        $this->assertStringContainsString(lang('Access.twoFactor.cliNotFound'), $this->getStreamFilterBuffer());
    }

    // Helpers

    /** The mail of a request in this test goes to the fake too, so its codes can be read. */
    protected function freshServices(): void
    {
        parent::freshServices();

        if (isset($this->mail)) {
            Services::injectMock('mailTransport', $this->mail);
        }
    }

    /**
     * Turns it on through the service, then moves the clock past the step of the confirming code.
     *
     * @return array{0: string, 1: list<string>} the raw secret and the recovery codes
     */
    private function enable(User $admin): array
    {
        $service = service('twoFactor');
        $service->startEnrolment($admin);
        $secret = Totp::base32Decode((string) $service->pendingEnrolment($admin)['secret']);
        $codes  = $service->confirmEnrolment($admin, $this->totp($secret), '10.0.0.9');
        Time::setTestNow(Time::now()->addSeconds(Totp::PERIOD));
        $this->freshServices();

        return [$secret, $codes];
    }

    /** The challenge token of a password sign-in through the API. */
    private function challengeFor(string $kind, string $username = 'boss'): string
    {
        $client   = $kind === 'app' ? ['kind' => 'app', 'name' => 'Pixel', 'platform' => 'android'] : ['kind' => $kind];
        $response = $this->api('POST', 'api/v1/auth/password', ['username' => $username, 'password' => self::PASSWORD, 'client' => $client]);
        $this->assertProblem($response, 401, 'two_factor_required');

        return (string) $this->json($response)['challenge_token'];
    }

    private function secondStep(string $challenge, string $code): TestResponse
    {
        return $this->api('POST', 'api/v1/auth/two-factor', ['challenge_token' => $challenge, 'code' => $code]);
    }

    private function totp(string $secret, int $steps = 0): string
    {
        return Totp::code($secret, Totp::step(Time::now()->getTimestamp()) + $steps);
    }

    /** A code that matches no step of the window. */
    private function wrong(string $secret): string
    {
        $now   = Totp::step(Time::now()->getTimestamp());
        $taken = [Totp::code($secret, $now - 1), Totp::code($secret, $now), Totp::code($secret, $now + 1)];

        $n = 0;

        while (in_array(str_pad((string) $n, 6, '0', STR_PAD_LEFT), $taken, true)) {
            $n++;
        }

        return str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }

    private function assertSignedOut(): void
    {
        $this->assertArrayNotHasKey('user', $this->session);
    }
}
