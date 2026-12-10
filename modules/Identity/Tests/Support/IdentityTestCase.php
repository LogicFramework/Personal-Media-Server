<?php

declare(strict_types=1);

namespace Modules\Identity\Tests\Support;

use CodeIgniter\I18n\Time;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Security;
use Config\Services;
use Modules\Identity\Services\AccountService;
use Modules\Identity\Services\Profile;

/**
 * PostgreSQL-backed tests with a browser-like session carried between requests.
 * The accounts are throwaway ones that exist only in the test database.
 */
abstract class IdentityTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected const PASSWORD = 'throwaway-Lantern-47';
    private const TOKEN      = '0123456789abcdef0123456789abcdef';

    protected $migrate = true;
    protected $refresh = true;
    protected $namespace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = [];
        // A fixed token can be posted back as it is.
        config(Security::class)->tokenRandomize = false;
        service('superglobals')->setCookieArray([]);
        // Attempt counters must not carry over from the previous test.
        Services::resetSingle('throttler');
        service('cache')->clean();
        $this->freshServices();
    }

    protected function tearDown(): void
    {
        Time::setTestNow();

        parent::tearDown();
    }

    protected function createAccount(string $username, string $role = AccountService::ROLE_MEMBER): User
    {
        return service('accounts')->create($username, self::PASSWORD, $role);
    }

    protected function createProfile(User $account, string $name, string $pin = ''): Profile
    {
        return service('profiles')->create($account, ['name' => $name, 'avatar' => 'fox', 'pin' => $pin]);
    }

    protected function actingAs(User $account): void
    {
        $now           = Time::now()->getTimestamp();
        $this->session = [
            'user'             => ['id' => $account->id],
            'pms_signed_in_at' => $now,
            'pms_seen_at'      => $now,
        ];
    }

    protected function travel(int $seconds): void
    {
        Time::setTestNow(Time::now()->addSeconds($seconds));
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function submit(string $path, array $fields = []): TestResponse
    {
        $this->session['csrf_test_name'] ??= self::TOKEN;

        return $this->send('POST', $path, $fields + ['csrf_test_name' => $this->session['csrf_test_name']]);
    }

    protected function visit(string $path): TestResponse
    {
        return $this->send('GET', $path);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string>     $headers added to those of a browser
     */
    protected function api(string $method, string $path, ?array $body = null, array $headers = []): TestResponse
    {
        $this->session['csrf_test_name'] ??= self::TOKEN;
        $this->headers     = $headers + ['X-CSRF-TOKEN' => $this->session['csrf_test_name'], 'Content-Type' => 'application/json'];
        $this->requestBody = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);

        return $this->send($method, $path);
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(TestResponse $response): array
    {
        return json_decode((string) $response->response()->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed>|null $params
     */
    protected function send(string $method, string $path, ?array $params = null): TestResponse
    {
        $this->freshServices();

        try {
            return $this->call($method, $path, $params);
        } finally {
            $this->session     = $_SESSION;
            $this->headers     = [];
            $this->requestBody = '';
        }
    }

    /**
     * Services that remember the previous request.
     */
    protected function freshServices(): void
    {
        foreach (['auth', 'security', 'response', 'redirectresponse', 'renderer', 'signIn', 'firstSetup', 'accounts', 'profiles', 'activeProfile', 'clientContext', 'devices', 'pairing', 'language'] as $name) {
            Services::resetSingle($name);
        }
    }
}
