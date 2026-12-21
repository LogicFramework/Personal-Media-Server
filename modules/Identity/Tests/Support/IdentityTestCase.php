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
use Modules\Identity\Services\WebSessions;

/**
 * Database tests with a browser-like session carried between requests.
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
        $account = service('accounts')->create($username, self::PASSWORD, $role);

        // Members join by invitation in the product; tests give theirs everything (all libraries, converting and download) unless a test says otherwise.
        if ($role === AccountService::ROLE_MEMBER) {
            service('accessGrants')->add((int) $account->id, [['scope' => 'all']], null, null, 'test');
            // Limits default to "no converting, no download" for a real member; tests that are not about limits start unrestricted.
            db_connect()->table('account_access')->where('user_id', (int) $account->id)->update(['allow_transcoding' => 1, 'allow_download' => 1]);
        }

        return $account;
    }

    /**
     * Replaces what a member may see: nothing but the given grants (none: nothing at all).
     *
     * @param list<array{scope: string, scope_id?: int}> $scopes e.g. [['scope' => 'library', 'scope_id' => 3]]
     */
    protected function restrictTo(User $member, array $scopes = []): void
    {
        service('accessGrants')->revokeAll((int) $member->id, (int) $member->id);

        // A revoked grant is never revived by add(): a test that restricts again starts from clean rows.
        foreach ($scopes as $scope) {
            $this->db->table('access_grants')->where(['user_id' => (int) $member->id, 'scope' => $scope['scope'], 'invitation_id' => null])
                ->where('COALESCE(scope_id, 0) = ' . (int) ($scope['scope_id'] ?? 0), null, false)->delete();
        }

        if ($scopes !== []) {
            service('accessGrants')->add((int) $member->id, $scopes, null, null, 'test');
        }
    }

    /** The one identity of the account, named as asked (contract revision 2: there is no second profile). */
    protected function createProfile(User $account, string $name, string $pin = ''): Profile
    {
        return service('profiles')->update($account, ['name' => $name]);
    }

    protected function actingAs(User $account): void
    {
        $now           = Time::now()->getTimestamp();
        $web           = (new WebSessions(db_connect()))->start((int) $account->id, '127.0.0.1');
        $this->session = [
            'user'             => ['id' => $account->id],
            'pms_signed_in_at' => $now,
            'pms_seen_at'      => $now,
            'pms_web_session'  => $web['token'],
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
        foreach (['auth', 'security', 'response', 'csp', 'redirectresponse', 'renderer', 'signIn', 'firstSetup', 'accounts', 'profiles', 'activeProfile', 'clientContext', 'devices', 'pairing', 'language', 'mailSettings', 'mailTransport', 'captchaSettings', 'captcha', 'instanceInfo', 'accessMail', 'members', 'accessGrants', 'invitations', 'loginChallenges', 'appCredentials', 'nativeAuth', 'permissions', 'sessionRegistry', 'accessLogin', 'recovery', 'twoFactor'] as $name) {
            Services::resetSingle($name);
        }
    }
}
