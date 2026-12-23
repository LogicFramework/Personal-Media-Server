<?php

declare(strict_types=1);

namespace Modules\Access\Controllers;

use App\Controllers\BaseController;
use App\Support\Demo;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Config\Pms;
use Config\Session;
use Modules\Access\Services\AccessException;
use Modules\Access\Services\DevSignIn;
use Modules\Identity\Filters\RequireAccount;
use Modules\Identity\Services\IdentityException;
use Modules\Identity\Services\WebSessions;

/**
 * The browser sign-in pages: email, code, and the administrator's password. No page here says
 * whether an address belongs to anyone. The transaction id travels in the server-side session, never
 * in a URL. An account with two-factor sign-in continues on /login/two-factor; its challenge token
 * is kept in the session too.
 */
class LoginController extends BaseController
{
    /** Session key: the challenge of a sign-in waiting for its second factor. */
    public const TWO_FACTOR = 'pms_login_2fa';

    private const TX    = 'pms_login_tx';
    private const EMAIL = 'pms_login_email';
    private const FOR   = 'pms_login_for';

    /** How many sign-ins of the public demo's shared account are kept; the longest unused go first. */
    public const DEMO_SESSIONS = 5000;

    public function show(): RedirectResponse|string
    {
        if (service('signIn')->currentUser() !== null) {
            return redirect()->to('/');
        }

        // A new installation has nobody to sign in: send the visitor to the setup.
        if (service('firstSetup')->isOpen()) {
            return redirect()->to('/setup');
        }

        // The public demo lets everyone straight in. A browser that sends no cookie back yet is
        // asked once to come again, and then gets the filled form: never a loop of redirects.
        if (Demo::on() && ($visitors = $this->demoAccount()) !== null) {
            if ($this->sendsSessionCookie()) {
                return $this->enterDemo($visitors);
            }

            if ($this->request->getGet('enter') !== null) {
                return $this->passwordPage();
            }

            session()->keepFlashdata('error');
            session()->keepFlashdata('message');

            return redirect()->to('/login?enter=1');
        }

        // The public demo has one account, with a password: no code to ask for.
        if (Demo::on()) {
            // What brought the visitor here is still to be said on the next page.
            session()->keepFlashdata('error');
            session()->keepFlashdata('message');

            return redirect()->to('/login/password');
        }

        return $this->page('Modules\Access\Views\login', lang('Access.login.title'), [
            'email'     => (string) session('email'),
            'devSignIn' => DevSignIn::allowed(ENVIRONMENT, $this->request->getHeaderLine('Host'), $this->request->getIPAddress()),
        ]);
    }

    /** POST /login: asks for the code. */
    public function start(): RedirectResponse
    {
        return $this->begin('login', null, '/login', '/login/code');
    }

    public function code(): RedirectResponse|string
    {
        if (! is_string(session(self::TX))) {
            return redirect()->to('/login');
        }

        return $this->page('Modules\Access\Views\code', lang('Access.login.codeTitle'), [
            'email'   => (string) session(self::EMAIL),
            'action'  => '/login/code',
            'resend'  => '/login/resend',
            'purpose' => (string) session(self::FOR),
        ]);
    }

    public function verify(): RedirectResponse
    {
        $tx = session(self::TX);

        if (! is_string($tx)) {
            return redirect()->to('/login');
        }

        try {
            $result = service('loginChallenges')->verify($tx, $this->field('code'));
        } catch (AccessException $e) {
            // A spent or dead transaction is over; a wrong code may be tried again.
            if (in_array($e->errorCode, ['transaction_expired', 'account_suspended', 'access_expired', 'invitation_not_found'], true)) {
                session()->remove([self::TX, self::EMAIL, self::FOR]);

                return redirect()->to('/login')->with('error', $e->getMessage());
            }

            return redirect()->to('/login/code')->with('error', $e->getMessage());
        }

        session()->remove([self::TX, self::EMAIL, self::FOR]);

        return $this->signInOrAsk($result['user'], $this->request->getIPAddress(), '/login');
    }

    public function resend(): RedirectResponse
    {
        $tx = session(self::TX);

        if (! is_string($tx)) {
            return redirect()->to('/login');
        }

        try {
            service('captcha')->check($this->captchaToken(), $this->request->getIPAddress());
            service('loginChallenges')->resend($tx, $this->request->getIPAddress(), $this->request->getLocale());
        } catch (AccessException $e) {
            return redirect()->to('/login/code')->with('error', $e->getMessage());
        }

        return redirect()->to('/login/code')->with('message', lang('Access.login.resent'));
    }

    public function password(): RedirectResponse|string
    {
        if (service('signIn')->currentUser() !== null) {
            return redirect()->to('/');
        }

        if (Demo::on() && ($visitors = $this->demoAccount()) !== null) {
            if ($this->sendsSessionCookie()) {
                return $this->enterDemo($visitors);
            }

            session()->keepFlashdata('error');
            session()->keepFlashdata('message');

            return redirect()->to('/login?enter=1');
        }

        return $this->passwordPage();
    }

    private function passwordPage(): string
    {
        // In the public demo the form arrives filled: the password is public there.
        $demoPassword = Demo::on() ? config(Pms::class)->demoPassword : null;

        return $this->page('Modules\Access\Views\password', lang('Access.login.passwordTitle'), [
            'username'     => $demoPassword === null ? (string) session('username') : Demo::USERNAME,
            'demoPassword' => $demoPassword,
        ]);
    }

    /** The demo's account, while it may sign in without a second step; null shows the ordinary page. */
    private function demoAccount(): ?User
    {
        $user = auth()->getProvider()->findByCredentials(['username' => Demo::USERNAME]);

        if (
            $user === null || $user->isBanned() || service('twoFactor')->isEnabled((int) $user->id)
            || service('members')->state((int) $user->id) === 'suspended' || ! service('signIn')->mayStillUse((int) $user->id)
        ) {
            return null;
        }

        return $user;
    }

    private function sendsSessionCookie(): bool
    {
        return $this->request->getCookie(config(Session::class)->cookieName) !== null;
    }

    /**
     * Signs a visitor of the public demo in: no password travels to the browser. An address that asks
     * too often gets the filled form instead, so that it cannot push the other visitors' sessions out.
     */
    private function enterDemo(User $user): RedirectResponse|string
    {
        try {
            service('attemptThrottle')->hitDemoEntry($this->request->getIPAddress());
        } catch (IdentityException) {
            return $this->passwordPage();
        }

        // Anonymous traffic opens these, bots too: their number stays bounded.
        (new WebSessions(db_connect()))->keepNewest((int) $user->id, self::DEMO_SESSIONS - 1);
        session()->keepFlashdata('error');
        session()->keepFlashdata('message');

        return $this->signInOrAsk($user, $this->request->getIPAddress(), '/login/password');
    }

    public function signInWithPassword(): RedirectResponse
    {
        $username = $this->field('username');
        $address  = $this->request->getIPAddress();

        try {
            service('captcha')->check($this->captchaToken(), $address);
            $user = service('accessLogin')->adminPassword($username, $this->field('password'), $address);
        } catch (AccessException | IdentityException $e) {
            // Only the username is repopulated: a password must never reach the session.
            return redirect()->to('/login/password')->with('error', $e->getMessage())->with('username', mb_substr($username, 0, 30));
        }

        return $this->signInOrAsk($user, $address, '/login/password');
    }

    /** GET /login/two-factor: the second step of a sign-in that is waiting for it. */
    public function twoFactor(): RedirectResponse|string
    {
        if (! is_string(session(self::TWO_FACTOR))) {
            return redirect()->to('/login');
        }

        return $this->page('Modules\Access\Views\two_factor', lang('Access.twoFactor.title'));
    }

    public function verifyTwoFactor(): RedirectResponse
    {
        $token = session(self::TWO_FACTOR);

        if (! is_string($token)) {
            return redirect()->to('/login');
        }

        try {
            service('accessLogin')->completeTwoFactor($token, $this->field('code'), $this->request->getIPAddress());
        } catch (AccessException | IdentityException $e) {
            // A wrong code may be tried again (and too_many_attempts waits); anything else starts over.
            if (in_array($e->errorCode, ['two_factor_invalid', 'too_many_attempts'], true)) {
                return redirect()->to('/login/two-factor')->with('error', $e->getMessage());
            }

            session()->remove(self::TWO_FACTOR);

            return redirect()->to('/login')->with('error', $e->getMessage());
        }

        session()->remove(self::TWO_FACTOR);

        return redirect()->to($this->afterSignIn())->withCookies();
    }

    /**
     * Opens the browser session after the first factor, or sends an account with two-factor
     * sign-in to its second step.
     */
    protected function signInOrAsk(User $user, string $address, string $failTo): RedirectResponse
    {
        try {
            service('accessLogin')->complete($user, ['kind' => 'browser'], $address);
        } catch (AccessException $e) {
            if ($e->errorCode === 'two_factor_required') {
                session()->set(self::TWO_FACTOR, (string) $e->extra['challenge_token']);

                return redirect()->to('/login/two-factor');
            }

            return redirect()->to($failTo)->with('error', $e->getMessage());
        }

        return redirect()->to($this->afterSignIn())->withCookies();
    }

    /**
     * Asks for a code and remembers the transaction in the session.
     */
    protected function begin(string $purpose, ?string $invitation, string $failTo, string $okTo): RedirectResponse
    {
        $email = $this->field('email');

        try {
            service('captcha')->check($this->captchaToken(), $this->request->getIPAddress());

            $answer = service('loginChallenges')->start(
                $email,
                $purpose,
                $invitation,
                ['kind' => 'browser'],
                $this->request->getIPAddress(),
                $this->request->getLocale(),
            );
        } catch (AccessException $e) {
            return redirect()->to($failTo)->with('error', $e->getMessage())->with('email', mb_substr($email, 0, 254));
        }

        session()->set([self::TX => $answer['transaction_id'], self::EMAIL => mb_substr($email, 0, 254), self::FOR => $purpose]);

        return redirect()->to($okTo);
    }

    /** @param array<string, mixed> $data */
    protected function page(string $view, string $title, array $data = []): string
    {
        $captcha = service('captchaSettings')->publicInfo();

        if ($captcha !== null) {
            // The challenge is Google's; only the pages that show it may load it.
            $csp = $this->response->getCSP();
            $csp->addScriptSrc(['https://www.google.com/recaptcha/', 'https://www.gstatic.com/recaptcha/']);
            $csp->addFrameSrc(['https://www.google.com/recaptcha/', 'https://recaptcha.google.com/recaptcha/']);
        }

        return view($view, ['title' => $title, 'captcha' => $captcha] + $data);
    }

    protected function captchaToken(): string
    {
        $value = $this->request->getPost('g-recaptcha-response');

        return is_string($value) ? $value : '';
    }

    protected function field(string $name): string
    {
        $value = $this->request->getPost($name);

        return is_string($value) ? $value : '';
    }

    /** The /pair or /app-signin visit that was waiting for this sign-in, else home. */
    private function afterSignIn(): string
    {
        $pair = session(RequireAccount::PENDING_PAIR);

        if (is_string($pair)) {
            session()->remove(RequireAccount::PENDING_PAIR);

            return $pair === '' ? '/pair' : '/pair?code=' . $pair;
        }

        $app = session(RequireAccount::PENDING_APP);

        if (is_string($app)) {
            session()->remove(RequireAccount::PENDING_APP);

            return '/app-signin' . ($app === '' ? '' : '?code=' . $app);
        }

        return '/';
    }
}
