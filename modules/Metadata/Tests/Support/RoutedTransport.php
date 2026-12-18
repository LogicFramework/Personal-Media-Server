<?php

declare(strict_types=1);

namespace Modules\Metadata\Tests\Support;

use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\Mock\MockCURLRequest;
use Config\App;

/**
 * A pretend TMDB that answers by address, for work whose order does not matter.
 * Nothing leaves the process.
 */
final class RoutedTransport extends MockCURLRequest
{
    /** @var list<string> path of every request, without the leading "/3/" or "/t/p/" */
    public array $paths = [];

    /** @var list<array<int, mixed>> cURL options of every request */
    public array $sent = [];

    /** Nothing can be reached. */
    public bool $down = false;

    /** Answered to everything when set. */
    public ?int $status = null;

    /** @var array<string, string> sent with $status */
    public array $replyHeaders = [];

    /** @var array<string, array<array-key, mixed>|string> body by path */
    public array $routes = [];

    public static function create(): self
    {
        $app = config(App::class);

        return new self($app, new URI(), new Response($app));
    }

    protected function sendRequest(array $curlOptions = []): string
    {
        $path          = (string) preg_replace('#^/(?:3|t/p)/#', '', (string) parse_url((string) $curlOptions[CURLOPT_URL], PHP_URL_PATH));
        $this->paths[] = $path;
        $this->sent[]  = $curlOptions;

        if ($this->down) {
            throw HTTPException::forCurlError('7', 'Connection refused');
        }

        // A route may be given for one language only, as "tv/1/season/1?language=ro".
        parse_str((string) parse_url((string) $curlOptions[CURLOPT_URL], PHP_URL_QUERY), $query);
        $body   = $this->routes[$path . '?language=' . (is_string($query['language'] ?? null) ? $query['language'] : '')] ?? $this->routes[$path] ?? null;
        $status = $this->status ?? ($body === null ? 404 : 200);
        $head   = "HTTP/1.1 {$status} Status\r\n";

        foreach ($this->replyHeaders as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }

        $body ??= ['success' => false, 'status_code' => 34];

        return $head . "\r\n" . (is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body);
    }
}
