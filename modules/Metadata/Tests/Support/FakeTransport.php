<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests\Support;

use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;
use LogicException;

/**
 * The framework's cURL client with a scripted network: nothing leaves the process.
 */
final class FakeTransport extends MockCURLRequest
{
    /** @var list<array<int, mixed>> cURL options of every request made */
    public array $sent = [];

    /** @var list<HTTPException|string> */
    private array $queue = [];

    public static function create(): self
    {
        $app = config(App::class);

        return new self($app, new URI(), new Response($app));
    }

    /**
     * @param array<array-key, mixed>|string $body
     * @param array<string, string>          $headers
     */
    public function respond(array|string $body, int $status = 200, array $headers = []): self
    {
        $head = "HTTP/1.1 {$status} Status\r\n";

        foreach ($headers + ['Content-Type' => 'application/json'] as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }

        $this->queue[] = $head . "\r\n" . (is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body);

        return $this;
    }

    public function fail(string $code = '28', string $message = 'Operation timed out'): self
    {
        $this->queue[] = HTTPException::forCurlError($code, $message);

        return $this;
    }

    public function url(int $request = 0): string
    {
        return (string) $this->sent[$request][CURLOPT_URL];
    }

    /**
     * @return array<array-key, mixed>
     */
    public function query(int $request = 0): array
    {
        parse_str((string) parse_url($this->url($request), PHP_URL_QUERY), $query);

        return $query;
    }

    protected function sendRequest(array $curlOptions = []): string
    {
        $this->sent[] = $curlOptions;

        $next = array_shift($this->queue) ?? throw new LogicException('Unexpected request: ' . $curlOptions[CURLOPT_URL]);

        if ($next instanceof HTTPException) {
            throw $next;
        }

        return $next;
    }
}
