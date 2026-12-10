<?php

declare(strict_types=1);

namespace Modules\Identity\Tests\Support;

use CodeIgniter\Test\TestResponse;

/**
 * Requests of apps and televisions, for a subclass of IdentityTestCase.
 */
trait SendsDeviceRequests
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
}
