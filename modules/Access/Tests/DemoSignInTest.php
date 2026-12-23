<?php

declare(strict_types=1);

namespace Modules\Access\Tests;

use App\Session\SqliteHandler;
use App\Support\Demo;
use CodeIgniter\I18n\Time;
use Config\Pms;
use Config\Security;
use Config\Services;
use Config\Session;
use Modules\Access\Controllers\LoginController;
use Modules\Access\Tests\Support\DemoTestCase;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\WebSessions;

/**
 * The public demo's sign-in: the form arrives filled, and strangers guessing at
 * the one shared account cannot lock the next visitor out.
 *
 * @internal
 */
final class DemoSignInTest extends DemoTestCase
{
    private string $passwordBefore = '';

    private bool $redirectBefore = false;

    protected function setUp(): void
    {
        parent::setUp();

        // A shared one would keep the attempt counts of the test before.
        Services::resetSingle('attemptThrottle');

        $this->passwordBefore = config(Pms::class)->demoPassword;
        $this->redirectBefore = config(Security::class)->redirect;

        $this->demoAdmin();
        config(Pms::class)->demoPassword = self::PASSWORD;
        $this->demo();
    }

    protected function tearDown(): void
    {
        config(Pms::class)->demoPassword = $this->passwordBefore;
        config(Security::class)->redirect = $this->redirectBefore;

        parent::tearDown();
    }

    /**
     * The session as the last request left it: read through a method, because static analysis
     * cannot see that a request changes the property.
     *
     * @return array<array-key, mixed>
     */
    private function kept(): array
    {
        return (array) $this->session;
    }

    public function testOpeningTheSiteSignsTheVisitorIn(): void
    {
        $this->withSessionCookie();

        foreach (['login', 'login/password'] as $path) {
            $this->session = [];

            $this->visit($path)->assertRedirectTo(site_url('/'));

            $this->assertNotNull($this->kept()['user']['id'] ?? null);
            $this->visit('account')->assertStatus(200);
        }
    }

    public function testABrowserWithoutACookieIsAskedOnceAndThenGetsTheForm(): void
    {
        $this->visit('login')->assertRedirectTo(site_url('login?enter=1'));
        $this->visit('login/password')->assertRedirectTo(site_url('login?enter=1'));

        $this->assertSame(self::PASSWORD, $this->valueOf($this->form(), 'password'));
        $this->assertArrayNotHasKey('user', $this->session);
        $this->assertSame(0, db_connect()->table('web_sessions')->countAllResults());
    }

    public function testADisabledOrMissingAccountGetsTheOrdinaryPage(): void
    {
        $this->withSessionCookie();
        db_connect()->table('users')->where('username', Demo::USERNAME)->update(['status' => 'banned']);

        $this->visit('login')->assertRedirectTo(site_url('login/password'));
        $this->visit('login/password')->assertStatus(200);

        db_connect()->table('users')->where('username', Demo::USERNAME)->update(['username' => 'gone']);

        $this->visit('login/password')->assertStatus(200);
        $this->assertArrayNotHasKey('user', $this->session);
    }

    public function testWithDemoOffNobodyIsSignedInByOpeningTheSite(): void
    {
        $this->demo(false);
        $this->withSessionCookie();

        $this->visit('login')->assertStatus(200);
        $this->visit('login/password')->assertStatus(200);
        $this->visit('account')->assertRedirectTo(site_url('login'));

        $this->assertArrayNotHasKey('user', $this->session);
        $this->assertSame(0, db_connect()->table('web_sessions')->countAllResults());
    }

    public function testTheSharedAccountKeepsABoundedNumberOfSessions(): void
    {
        $id   = (int) db_connect()->table('users')->where('username', Demo::USERNAME)->get()->getRow()->id;
        $web  = new WebSessions(db_connect());
        $keep = LoginController::DEMO_SESSIONS;

        // As many as fit, written in one statement, and then three more.
        db_connect()->query(
            'WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < ?)
             INSERT INTO web_sessions (user_id, token_hash, name, ip, created_at, last_used_at, expires_at)
             SELECT ?, \'hash-\' || i, \'Browser\', \'10.1.0.1\', 1, 1, ? FROM n',
            [$keep, $id, time() + 86_400],
        );

        for ($i = 0; $i < 3; $i++) {
            $web->start($id, '10.1.0.1');
        }

        $this->withSessionCookie();
        $this->visit('login')->assertRedirectTo(site_url('/'));

        $this->assertSame($keep, db_connect()->table('web_sessions')->countAllResults());
    }

    public function testOneAddressCannotPushOutTheSessionOfAnother(): void
    {
        Time::setTestNow('2026-12-24 12:00:00');
        $this->withSessionCookie();

        try {
            $this->from('10.1.0.1');
            $this->visit('login')->assertRedirectTo(site_url('/'));
            $visitor = $this->session;

            // Twenty minutes of one address asking for a session without end, from all of its /64 network.
            for ($minute = 0; $minute < 20; $minute += 5) {
                Time::setTestNow(sprintf('2026-12-24 12:%02d:30', $minute));

                for ($i = 0; $i < 35; $i++) {
                    $this->from('2001:db8:1:2::' . dechex($i + 1));
                    $this->session = [];
                    $last = $this->visit($i % 2 === 0 ? 'login' : 'login/password');
                }

                // Over the limit: the filled form, and nobody signed in.
                $last->assertStatus(200);
                $this->assertSame(self::PASSWORD, $this->valueOf((string) $last->response()->getBody(), 'password'));
                $this->assertArrayNotHasKey('user', $this->session);
            }

            // 30 at once and what refills in 15 minutes, beside the first visitor's own.
            $rows = db_connect()->table('web_sessions')->countAllResults();
            $this->assertLessThanOrEqual(1 + 30 * 4, $rows);
            // Twelve hours of it are fewer than the sessions kept, and one in use is never among the oldest.
            $this->assertGreaterThan(12 * 30 * 12, LoginController::DEMO_SESSIONS);

            $this->from('10.1.0.1');
            $this->session = $visitor;
            $this->visit('account')->assertStatus(200);

            // Another network still comes in.
            $this->from('2001:db8:1:3::1');
            $this->session = [];
            $this->visit('login')->assertRedirectTo(site_url('/'));
        } finally {
            service('superglobals')->unsetServer('REMOTE_ADDR');
        }
    }

    public function testASignedInSessionIsKeptForADayAndAnotherForAnHour(): void
    {
        foreach (['a' => 'user|a:1:{s:2:"id";i:1;}', 'b' => '__ci_last_regenerate|i:1;'] as $id => $data) {
            $handler = new SqliteHandler(config(Session::class), '10.1.0.1');
            $handler->open('', 'ci_session');
            $handler->read(str_repeat($id, 32));
            $handler->write(str_repeat($id, 32), $data);
            $handler->close();
        }

        $left = fn (string $id): int => config(Session::class)->expiration - (int) db_connect()->query(
            "SELECT strftime('%s', 'now') - strftime('%s', timestamp) AS age FROM ci_sessions WHERE id = ?",
            ['ci_session:' . str_repeat($id, 32)],
        )->getRow()->age;

        $this->assertEqualsWithDelta(86_400, $left('a'), 60);
        $this->assertEqualsWithDelta(3_600, $left('b'), 60);
    }

    public function testAMessageSurvivesTheWayToThePasswordForm(): void
    {
        // A flash message already read once: it goes away unless it is kept.
        $this->session = ['error' => 'Something ended.', '__ci_vars' => ['error' => 'old']];

        $this->visit('login');

        // "new" again: the next request still has it.
        $this->assertSame('new', $this->kept()['__ci_vars']['error'] ?? null);
    }

    public function testTheFormArrivesFilled(): void
    {
        $body = $this->form();

        $this->assertSame(Demo::USERNAME, $this->valueOf($body, 'username'));
        $this->assertSame(self::PASSWORD, $this->valueOf($body, 'password'));
        $this->assertStringNotContainsString('href="/login"', $body);
    }

    public function testThePasswordIsEscaped(): void
    {
        config(Pms::class)->demoPassword = 'a"><b>';

        $body = $this->form();

        $this->assertStringNotContainsString('<b>', $body);
    }

    public function testWithDemoOffTheFormIsEmpty(): void
    {
        $this->demo(false);

        $body = (string) $this->visit('login/password')->response()->getBody();

        $this->assertSame('', $this->valueOf($body, 'username'));
        $this->assertNull($this->valueOf($body, 'password'));
        $this->assertStringContainsString('href="/login"', $body);
    }

    public function testTheFilledValuesSignIn(): void
    {
        $body = $this->form();

        $response = $this->submit('login/password', [
            'username' => $this->valueOf($body, 'username'),
            'password' => $this->valueOf($body, 'password'),
        ]);

        $response->assertRedirectTo(site_url('/'));
        $this->assertNotNull($this->kept()['user']['id'] ?? null);
    }

    public function testStrangersGuessingDoNotLockTheNextVisitorOut(): void
    {
        Time::setTestNow(Time::now());

        // Three addresses at their limit of 20: far above what one username may take.
        for ($i = 0; $i < 60; $i++) {
            $this->assertRefused('invalid_credentials', Demo::USERNAME, 'wrong-password', '10.1.0.' . $i % 3);
        }

        $user = service('accessLogin')->adminPassword(Demo::USERNAME, self::PASSWORD, '10.2.0.1');

        $this->assertSame(Demo::USERNAME, $user->username);
    }

    public function testOneAddressStopsAfterSixtyAttempts(): void
    {
        Time::setTestNow(Time::now());

        for ($i = 0; $i < 60; $i++) {
            service('attemptThrottle')->hit(Demo::USERNAME, '10.1.0.1');
        }

        $this->assertRefused('too_many_attempts', 'DEMO', self::PASSWORD, '10.1.0.1');
    }

    public function testAnotherUsernameKeepsTheOrdinaryLimits(): void
    {
        Time::setTestNow(Time::now());
        // The demo's larger allowance of this address is no help for another name.
        service('attemptThrottle')->hit(Demo::USERNAME, '10.1.0.1');

        for ($i = 0; $i < 5; $i++) {
            service('attemptThrottle')->hit('boss', '10.1.0.1');
        }

        $this->expectException(IdentityException::class);
        service('attemptThrottle')->hit('boss', '10.1.0.1');
    }

    public function testWithDemoOffTheNameDemoKeepsTheOrdinaryLimits(): void
    {
        Time::setTestNow(Time::now());
        $this->demo(false);

        for ($i = 0; $i < 5; $i++) {
            service('attemptThrottle')->hit(Demo::USERNAME, '10.1.0.1');
        }

        $this->assertRefused('too_many_attempts', Demo::USERNAME, self::PASSWORD, '10.1.0.1');
    }

    public function testAnExpiredFormComesBackFilled(): void
    {
        // As in production, where the default of this setting is on.
        config(Security::class)->redirect = true;
        $this->form();

        $response = $this->submit('login/password', [
            'csrf_test_name' => 'left-open-overnight',
            'username'       => Demo::USERNAME,
            'password'       => self::PASSWORD,
        ]);

        // Back to the page it came from; the query is not part of what a test request records.
        $response->assertRedirectTo(site_url('login'));
        $this->assertArrayNotHasKey('user', $this->session);
        $this->assertSame(self::PASSWORD, $this->valueOf($this->form(), 'password'));
    }

    /** The filled form, as a browser without a cookie ends up with it. */
    private function form(): string
    {
        return (string) $this->send('GET', 'login', ['enter' => '1'])->response()->getBody();
    }

    private function from(string $address): void
    {
        service('superglobals')->setServer('REMOTE_ADDR', $address);
    }

    private function withSessionCookie(): void
    {
        service('superglobals')->setCookie(config(Session::class)->cookieName, str_repeat('c', 32));
    }

    /** The value attribute of an input of the page, or null when it has none. */
    private function valueOf(string $body, string $id): ?string
    {
        $this->assertSame(1, preg_match('/<input[^>]*\bid="' . $id . '"[^>]*>/', $body, $input));

        return preg_match('/\bvalue="([^"]*)"/', $input[0], $value) === 1 ? html_entity_decode($value[1], ENT_QUOTES) : null;
    }

    private function assertRefused(string $code, string $username, string $password, string $address): void
    {
        try {
            service('accessLogin')->adminPassword($username, $password, $address);
            $this->fail('The attempt was accepted.');
        } catch (IdentityException $e) {
            $this->assertSame($code, $e->errorCode);
        }
    }
}
