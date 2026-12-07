<?php

declare(strict_types=1);

namespace Modules\Sources\Tests\Support;

use Modules\Sources\Fetch\FetchException;
use Modules\Sources\Fetch\Resolver;
use Modules\Sources\Fetch\Target;
use Modules\Sources\Fetch\Transport;
use Modules\Sources\Fetch\TransportResponse;

/**
 * A resolver and a transport in one: names map to addresses, addresses serve
 * scripted answers, and every request that reached the "network" is recorded.
 */
final class FakeNetwork implements Resolver, Transport
{
    /** @var array<string, list<string>> */
    public array $names = [];

    /** @var array<string, TransportResponse> keyed by "host/path" */
    public array $pages = [];

    /** @var list<array{url: string, ip: string, headers: array<string, string>}> */
    public array $requests = [];

    public int $lookups = 0;

    public function resolve(string $host): array
    {
        $this->lookups++;

        return $this->names[$host] ?? [];
    }

    public function get(Target $target, string $ip, array $headers, int $maxBytes, ?string $sink = null): TransportResponse
    {
        $this->requests[] = ['url' => $target->url(), 'ip' => $ip, 'headers' => $headers];
        $page             = $this->pages[$target->host . $target->path] ?? new TransportResponse(404, ['content-type' => 'text/html'], 'not found');

        if (strlen($page->body) > $maxBytes) {
            throw new FetchException(FetchException::TOO_LARGE, 'The answer is larger than allowed.');
        }

        if ($sink !== null && $page->status >= 200 && $page->status < 300) {
            $file = fopen($sink, 'xb');
            fwrite($file, $page->body);
            fclose($file);

            return new TransportResponse($page->status, $page->headers, '');
        }

        return $page;
    }

    /** @param array<string, string> $headers */
    public function page(string $hostAndPath, string $body, array $headers = ['content-type' => 'text/html'], int $status = 200): void
    {
        $this->pages[$hostAndPath] = new TransportResponse($status, $headers, $body);
    }

    public function redirect(string $hostAndPath, string $location, int $status = 302): void
    {
        $this->pages[$hostAndPath] = new TransportResponse($status, ['location' => $location], '');
    }

    /** @return list<string> */
    public function urls(): array
    {
        return array_column($this->requests, 'url');
    }
}
