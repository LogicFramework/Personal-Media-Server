<?php

declare(strict_types=1);

namespace Tests\feature;

use App\Debug\ApiExceptionHandler;
use CodeIgniter\Debug\ExceptionHandlerInterface;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Exceptions;
use RuntimeException;
use Throwable;

/**
 * What the framework raises past the controllers answers an API client as application/problem+json
 * with CORS, and never shows the exception; pages keep the framework's handler.
 *
 * @internal
 */
final class ApiExceptionHandlerTest extends CIUnitTestCase
{
    public function testTheConfigUsesIt(): void
    {
        $this->assertInstanceOf(ApiExceptionHandler::class, config(Exceptions::class)->handler(500, new RuntimeException()));
    }

    public function testAnUnknownApiAddressIsAProblem(): void
    {
        [$response, $body] = $this->handle('api/v1/nothing-here', PageNotFoundException::forPageNotFound('Controller or its method is not found'), 404);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('not_found', $body['code']);
        $this->assertSame(404, $body['status']);
        $this->assertSame([], (array) $body['errors']);
        $this->assertStringNotContainsString('Controller', json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function testAnUncaughtErrorShowsNothingOfIt(): void
    {
        [$response, $body] = $this->handle('api/v1/me', new RuntimeException('database is locked in /var/www/secret.php'), 500);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('server_error', $body['code']);
        $raw = (string) $response->getBody();
        $this->assertStringNotContainsString('locked', $raw);
        $this->assertStringNotContainsString('secret', $raw);
        $this->assertStringNotContainsString('RuntimeException', $raw);
    }

    public function testAnotherClientErrorIsABadRequest(): void
    {
        [$response, $body] = $this->handle('api/v1/me', new RuntimeException('bad'), 400);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('bad_request', $body['code']);
    }

    public function testAStatusOutsideTheErrorsIsAServerError(): void
    {
        [$response, $body] = $this->handle('api/v1/me', new RuntimeException('odd'), 0);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('server_error', $body['code']);
    }

    public function testTheProblemCarriesCorsAndNoStore(): void
    {
        [$response] = $this->handle('api/v1/me', new RuntimeException(), 500);

        $this->assertStringStartsWith('application/problem+json', $response->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('Retry-After', $response->getHeaderLine('Access-Control-Expose-Headers'));
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
    }

    public function testPagesKeepTheFrameworkHandler(): void
    {
        $fallback = new class () implements ExceptionHandlerInterface {
            public int $calls = 0;

            public function handle(Throwable $exception, RequestInterface $request, ResponseInterface $response, int $statusCode, int $exitCode): void
            {
                $this->calls++;
            }
        };

        $response = new Response(config(App::class));
        (new ApiExceptionHandler($fallback))->handle(new RuntimeException(), $this->request('movies'), $response, 500, 1);

        $this->assertSame(1, $fallback->calls);
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
    }

    /** @return array{0: ResponseInterface, 1: array<string, mixed>} */
    private function handle(string $path, Throwable $exception, int $status): array
    {
        $fallback = new class () implements ExceptionHandlerInterface {
            public function handle(Throwable $exception, RequestInterface $request, ResponseInterface $response, int $statusCode, int $exitCode): void
            {
                throw new RuntimeException('An API request must not reach the page handler.');
            }
        };

        $response = new Response(config(App::class));
        ob_start();

        try {
            (new ApiExceptionHandler($fallback))->handle($exception, $this->request($path), $response, $status, 1);
        } finally {
            $sent = (string) ob_get_clean();
        }

        $this->assertSame((string) $response->getBody(), $sent);

        return [$response, json_decode($sent, true, 512, JSON_THROW_ON_ERROR)];
    }

    private function request(string $path): IncomingRequest
    {
        $config = config(App::class);

        return new IncomingRequest($config, new SiteURI($config, $path), null, new UserAgent());
    }
}
