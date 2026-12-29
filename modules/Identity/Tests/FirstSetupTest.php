<?php

declare(strict_types=1);

namespace Modules\Identity\Tests;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\Test\StreamFilterTrait;
use Modules\Identity\Config\Identity;
use Modules\Identity\Services\AttemptThrottle;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * The first administrator from the browser (ACC-02): open only while no account
 * exists, and only to whoever read the code on the server.
 *
 * @internal
 */
final class FirstSetupTest extends IdentityTestCase
{
    use StreamFilterTrait;

    private const FILE = WRITEPATH . 'setup.code';

    protected function setUp(): void
    {
        parent::setUp();
        $this->forget();
    }

    protected function tearDown(): void
    {
        $this->forget();

        parent::tearDown();
    }

    public function testASignInVisitorGoesToTheSetupWhileNoAccountExists(): void
    {
        $this->assertStringEndsWith('/setup', (string) $this->visit('login')->getRedirectUrl());
        $this->assertStringEndsWith('/login', (string) $this->visit('account')->getRedirectUrl());
    }

    public function testTheSetupIsTheOnlyPublicPageAndAnswersOnlyWhileNoAccountExists(): void
    {
        $this->visit('setup')->assertStatus(200);
        $this->createAccount('someone');
        $this->assertNotFound(fn () => $this->visit('setup'));
        $this->assertNotFound(fn () => $this->submit('setup', $this->form('0000-0000-0000-0000')));
    }

    public function testThePageCreatesTheCodeButNeverShowsIt(): void
    {
        $response = $this->visit('setup');

        $response->assertStatus(200);
        $this->assertFileExists(self::FILE);
        $code = trim((string) file_get_contents(self::FILE));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $code);
        $response->assertDontSee($code);
        $response->assertDontSee(implode('-', str_split($code, 4)));
        // The command of the installed image (compose.yaml from the Quick Start), not of the development
        // stack, and how an installation from source (compose.prod.yaml) writes it.
        $response->assertSee('docker compose exec -u www-data pms pms-spark pms:setup:code');
        $response->assertSee('docker compose -f compose.prod.yaml');
    }

    public function testTheSetupPageLoadsTheCodeScriptAndSaysWhereTheCodeIs(): void
    {
        $response = $this->visit('setup');

        // The installer's link carries the code after the #; this script moves it into the field.
        $response->assertSee('/js/setup-code.js');
        $response->assertSee('No code?');
    }

    public function testTheLinkOptionPrintsOnlyTheLinkWithTheCodeInTheFragment(): void
    {
        command('pms:setup:code --link --base https://nas.local/');

        $this->assertMatchesRegularExpression('~\Ahttps://nas\.local/setup#code=[0-9a-f]{4}(-[0-9a-f]{4}){3}\n\z~', $this->getStreamFilterBuffer());
    }

    public function testWithoutABaseTheLinkIsThePathAlone(): void
    {
        command('pms:setup:code --link');

        $this->assertMatchesRegularExpression('~\A/setup#code=[0-9a-f]{4}(-[0-9a-f]{4}){3}\n\z~', $this->getStreamFilterBuffer());
    }

    public function testTheLinkOptionPrintsNothingOnceAnAccountExists(): void
    {
        $this->createAccount('first');

        command('pms:setup:code --link');

        $this->assertSame('', $this->getStreamFilterBuffer());
    }

    public function testTheCommandPrintsTheCode(): void
    {
        command('pms:setup:code');

        $code = trim((string) file_get_contents(self::FILE));
        $this->assertStringContainsString(implode('-', str_split($code, 4)), $this->getStreamFilterBuffer());
    }

    public function testTheCorrectCodeCreatesAnAdministratorSignsInAndClosesTheSetup(): void
    {
        $this->visit('setup');
        $code = strtoupper(implode('-', str_split(trim((string) file_get_contents(self::FILE)), 4)));

        $response = $this->submit('setup', $this->form($code));

        $this->assertSame(site_url('welcome'), $response->getRedirectUrl());
        $user = auth()->getProvider()->findByCredentials(['username' => 'boss']);
        $this->assertTrue($user->inGroup('admin'));
        $this->seeInDatabase('audit_events', ['event' => 'setup.completed', 'user_id' => $user->id]);
        $this->assertFileDoesNotExist(self::FILE);
        $this->visit('account')->assertStatus(200);

        $this->assertNotFound(fn () => $this->visit('setup'));
        $this->assertNotFound(fn () => $this->submit('setup', $this->form($code, 'second')));
        $this->assertCount(1, service('accounts')->all());
    }

    public function testAWrongCodeCreatesNothing(): void
    {
        $this->visit('setup');

        $response = $this->submit('setup', $this->form('0000-0000-0000-0000'));

        $this->assertStringEndsWith('/setup', (string) $response->getRedirectUrl());
        $this->assertSame([], service('accounts')->all());
        $this->assertFileExists(self::FILE);
        $this->assertStringNotContainsString(self::PASSWORD, (string) json_encode(session()->get()));
    }

    public function testNoCodeFileMeansNothingCanBeCreated(): void
    {
        $response = $this->submit('setup', $this->form('0000-0000-0000-0000'));

        $this->assertStringEndsWith('/setup', (string) $response->getRedirectUrl());
        $this->assertSame([], service('accounts')->all());
    }

    public function testAMismatchingPasswordCreatesNothing(): void
    {
        $this->visit('setup');
        $code = trim((string) file_get_contents(self::FILE));

        $this->submit('setup', ['password_again' => 'another-Password-12'] + $this->form($code));

        $this->assertSame([], service('accounts')->all());
    }

    public function testGuessingTheCodeIsThrottled(): void
    {
        $this->visit('setup');
        $this->visit('setup');
        $attempts = config(Identity::class)->attemptsPerAddress;

        for ($i = 0; $i < $attempts + 2; ++$i) {
            $this->submit('setup', $this->form(sprintf('%016x', $i)));
        }

        $code = trim((string) file_get_contents(self::FILE));
        $this->submit('setup', $this->form($code));

        $this->assertSame([], service('accounts')->all());
    }

    public function testTheSetupIsClosedWhenAnAccountExists(): void
    {
        $this->createAccount('someone');

        $this->assertNotFound(fn () => $this->visit('setup'));
        $this->assertFileDoesNotExist(self::FILE);
        $this->visit('login')->assertStatus(200);
        command('pms:setup:code');
        $this->assertStringContainsString('setup is done', $this->getStreamFilterBuffer());
    }

    public function testNeitherAUsernameCalledSetupNorAStrangerBlocksTheSetup(): void
    {
        $throttle = new AttemptThrottle(service('throttler'), config(Identity::class));

        for ($i = 0; $i < config(Identity::class)->attemptsPerUsername; $i++) {
            $throttle->hit('setup', '203.0.113.9');
        }

        for ($i = 0; $i < config(Identity::class)->attemptsPerAddress; $i++) {
            $throttle->hitSetup('203.0.113.9');
        }

        $this->visit('setup');
        $response = $this->submit('setup', $this->form(trim((string) file_get_contents(self::FILE))));

        $this->assertSame('', (string) ($this->session['error'] ?? ''));
        $this->assertSame(site_url('welcome'), $response->getRedirectUrl());
        $this->assertCount(1, service('accounts')->all());
    }

    private function assertNotFound(callable $request): void
    {
        try {
            $request();
        } catch (PageNotFoundException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The page should not exist.');
    }

    /** @return array<string, string> */
    private function form(string $code, string $username = 'boss'): array
    {
        return [
            'code'           => $code,
            'username'       => $username,
            'password'       => self::PASSWORD,
            'password_again' => self::PASSWORD,
        ];
    }

    private function forget(): void
    {
        if (is_file(self::FILE)) {
            unlink(self::FILE);
        }
    }
}
