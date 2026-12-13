<?php

declare(strict_types=1);

namespace Tests\feature;

use CodeIgniter\Test\TestResponse;
use Modules\Identity\Tests\Support\IdentityTestCase;

/**
 * Web apps on televisions have another origin than the server: the API allows
 * them, without cookies. `/server` lets an app check the address typed in.
 *
 * @internal
 */
final class ApiCorsTest extends IdentityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // With an account, /login is a page and not a redirect to the first setup.
        $this->createAccount('ana');
    }

    public function testPreflightNeedsNoSignIn(): void
    {
        foreach (['api/v1/me', 'api/v1/sessions/w7', 'api/v1/playback'] as $path) {
            $response = $this->send('OPTIONS', $path);

            $response->assertStatus(204);
            $this->assertHeader($response, 'Access-Control-Allow-Origin', '*');
            $this->assertHeader($response, 'Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept-Language');
            $this->assertHeader($response, 'Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS');
            $response->assertHeaderMissing('Access-Control-Allow-Credentials');
        }
    }

    public function testErrorsCarryCorsHeaders(): void
    {
        $response = $this->send('GET', 'api/v1/me');

        $response->assertStatus(401);
        $this->assertHeader($response, 'Access-Control-Allow-Origin', '*');
        $response->assertHeaderMissing('Access-Control-Allow-Credentials');
        // Only a preflight says what may be sent.
        $response->assertHeaderMissing('Access-Control-Allow-Methods');
    }

    public function testRetryAfterIsReadable(): void
    {
        // A script of another origin may read how long to wait after a 429.
        $response = $this->send('GET', 'api/v1/me');

        $response->assertStatus(401);
        $this->assertHeader($response, 'Access-Control-Expose-Headers', 'Retry-After');
        $this->send('GET', 'login')->assertHeaderMissing('Access-Control-Expose-Headers');
    }

    public function testSignedPicturesAreReadableFromOtherOrigins(): void
    {
        $preflight = $this->send('OPTIONS', 'artwork/pmsa_1_2_3_ab');

        $preflight->assertStatus(204);
        $this->assertHeader($preflight, 'Access-Control-Allow-Origin', '*');

        $refused = $this->send('GET', 'artwork/pmsa_1_2_3_ab');

        $refused->assertStatus(404);
        $this->assertHeader($refused, 'Access-Control-Allow-Origin', '*');
        $refused->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function testPagesCarryNone(): void
    {
        $response = $this->send('GET', 'login');

        $response->assertStatus(200);
        $response->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function testServerAnswersAnonymouslyWithoutAVersion(): void
    {
        // An app may still send the token of a device that was removed.
        $this->headers = ['Authorization' => 'Bearer nonsense'];
        $response      = $this->send('GET', 'api/v1/server');

        $response->assertStatus(200);
        $body = $this->json($response);
        $this->assertSame(['pms', 1, 2], [$body['product'], $body['api'], $body['contract_revision']]);
        $this->assertHeader($response, 'Access-Control-Allow-Origin', '*');
        $this->assertSame([], $response->response()->getCookies());
    }

    private function assertHeader(TestResponse $response, string $name, string $value): void
    {
        $this->assertSame($value, $response->response()->getHeaderLine($name), $name);
    }
}
