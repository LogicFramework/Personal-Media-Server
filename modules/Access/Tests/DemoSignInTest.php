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

    public function testOpeningTheSiteSignsTheVisitorIn(): void
    {
        $this->withSessionCookie();

        foreach (['login', 'login/password'] as $path) {
            $this->session = [];

            $this->visit($path)->assertRedirectTo(site_url('/'));

            $this->assertNotNull($this->session['user']['id'] ?? null);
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

        for ($i = 0; $i < $keep + 3; $i++) {
            $web->start($id, '10.1.0.1');
        }

        $this->withSessionCookie();
        $this->visit('login')->assertRedirectTo(site_url('/'));

        $this->assertSame($keep, db_connect()->table('web_sessions')->countAllResults());
    }

    public function testASignedInSessionIsKeptForADayOnly(): void
    {
        $handler = new SqliteHandler(config(Session::class), '10.1.0.1');
        $handler->open('', 'ci_session');
        $handler->read(str_repeat('a', 32));
        $handler->write(str_repeat('a', 32), 'user|a:1:{s:2:"id";i:1;}');
        $handler->close();

        $age = db_connect()->query("SELECT strftime('%s', 'now') - strftime('%s', timestamp) AS age FROM ci_sessions")->getRow()->age;

        $this->assertGreaterThan(config(Session::class)->expiration - 2 * 86_400, (int) $age);
    }

    public function testAMessageSurvivesTheWayToThePasswordForm(): void
    {
        // A flash message already read once: it goes away unless it is kept.
        $this->session = ['error' => 'Something ended.', '__ci_vars' => ['error' => 'old']];

        $this->visit('login');

        // "new" again: the next request still has it.
        $this->assertSame('new', $this->session['__ci_vars']['error'] ?? null);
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
        $this->assertNotNull($this->session['user']['id'] ?? null);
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
