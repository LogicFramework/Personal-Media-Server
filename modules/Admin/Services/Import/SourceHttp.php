<?php

declare(strict_types=1);

namespace Modules\Admin\Services\Import;

use Closure;
use JsonException;
use Modules\Admin\Services\NotificationTargets;
use Modules\Metadata\Services\BoundedCurlRequest;
use Throwable;

/**
 * GET requests to the server an administrator imports watch history from (ADM-10), in the worker
 * only: http and https, short timeouts, no redirects, a size limit, JSON answers. The key travels
 * in a header, never in the address. Errors name an HTTP status, "unreachable" or "invalid
 * answer", never an address or a key.
 */
final class SourceHttp
{
    /** An answer larger than this is given up on while it arrives. */
    private const MAX_BYTES = 64 * 1024 * 1024;

    /**
     * @param Closure(string, array<string, string>): array{0: int, 1: string}|null $get answers status and body;
     *                                                                                  throws when unreachable
     */
    public function __construct(private readonly ?Closure $get = null)
    {
    }

    /**
     * @param array<string, string>      $headers
     * @param array<string, string|int>  $query
     *
     * @return array<array-key, mixed>
     *
     * @throws ImportSourceException
     */
    public function json(string $base, string $path, array $query, array $headers): array
    {
        $url = rtrim($base, '/') . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));

        if (NotificationTargets::validUrl($base) === null || parse_url($base, PHP_URL_QUERY) !== null) {
            throw new ImportSourceException('invalid address');
        }

        $headers += ['Accept' => 'application/json', 'User-Agent' => 'PersonalMediaServer-import'];

        try {
            [$status, $body] = $this->get !== null ? ($this->get)($url, $headers) : self::get($url, $headers);
        } catch (Throwable) {
            throw new ImportSourceException('unreachable');
        }

        if ($status < 200 || $status >= 300) {
            throw new ImportSourceException('HTTP ' . $status);
        }

        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ImportSourceException('invalid answer');
        }

        return is_array($data) ? $data : throw new ImportSourceException('invalid answer');
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{0: int, 1: string}
     */
    private static function get(string $url, array $headers): array
    {
        $response = BoundedCurlRequest::create(self::MAX_BYTES)->request('GET', $url, [
            'headers'         => $headers,
            'timeout'         => 30,
            'connect_timeout' => 5,
            'http_errors'     => false,
            'allow_redirects' => false,
        ]);

        return [$response->getStatusCode(), (string) $response->getBody()];
    }
}
