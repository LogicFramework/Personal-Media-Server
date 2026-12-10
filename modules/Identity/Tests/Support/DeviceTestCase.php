<?php

declare(strict_types=1);

namespace Modules\Identity\Tests\Support;

use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Modules\Identity\Services\IssuedDevice;

/**
 * Requests of apps and televisions, which carry a device token instead of a
 * browser session.
 */
abstract class DeviceTestCase extends IdentityTestCase
{
    /**
     * The session a token request left behind; it should never write one.
     *
     * @var array<array-key, mixed>
     */
    protected array $tokenSession = [];

    /**
     * Sends a request the way an app does: the token in the Authorization
     * header, no session, no cookie, no CSRF token. The browser session of the
     * test is kept for later requests.
     *
     * @param array<string, mixed>|null $body
     */
    protected function bearer(string $token, string $method, string $path, ?array $body = null): TestResponse
    {
        return $this->stateless(['Authorization' => 'Bearer ' . $token], $method, $path, $body);
    }

    /**
     * An app's request without a token, such as signing in.
     *
     * @param array<string, mixed>|null $body
     */
    protected function anonymous(string $method, string $path, ?array $body = null): TestResponse
    {
        return $this->stateless([], $method, $path, $body);
    }

    /**
     * @param array<string, string>     $headers
     * @param array<string, mixed>|null $body
     */
    private function stateless(array $headers, string $method, string $path, ?array $body): TestResponse
    {
        $browser       = $this->session;
        $this->session = [];
        service('superglobals')->setCookieArray([]);

        $this->headers     = $headers + ['Content-Type' => 'application/json'];
        $this->requestBody = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR);

        try {
            return $this->send($method, $path);
        } finally {
            // The framework records the previous URL whenever $_SESSION exists, as it
            // always does in a test; in production, no token request starts a session.
            $this->tokenSession = array_diff_key($this->session, ['_ci_previous_url' => true]);
            $this->session      = $browser;
        }
    }

    protected function assertProblem(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status);
        $this->assertSame($code, $this->json($response)['code']);
    }

    protected function issue(User $account, string $platform = 'android', string $name = 'Phone'): IssuedDevice
    {
        $issued = service('devices')->create($account, $name, $platform, false, '10.0.0.7');
        $this->freshServices();

        return $issued;
    }

    protected function freshServices(): void
    {
        parent::freshServices();

        // It keeps the "sessions ended" time of the previous test's database.
        Services::resetSingle('settings');
    }
}
