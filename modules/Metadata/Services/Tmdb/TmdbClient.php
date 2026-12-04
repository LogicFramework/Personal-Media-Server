<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Tmdb;

use Closure;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Exceptions\AuthenticationException;
use Modules\Metadata\Exceptions\InvalidResponseException;
use Modules\Metadata\Exceptions\MetadataException;
use Modules\Metadata\Exceptions\NotFoundException;
use Modules\Metadata\Exceptions\ProviderUnavailableException;
use Modules\Metadata\Exceptions\RateLimitedException;
use Psr\Log\LoggerInterface;

/**
 * Authenticated GET requests against TMDB v3 with timeouts and bounded retries.
 *
 * The credential travels only in the Authorization header. Log messages and
 * exceptions name the endpoint path, never the headers or the query, and
 * transport exceptions are not chained because their traces hold the headers.
 */
class TmdbClient
{
    /** TMDB status codes meaning "no such record", one of which comes with HTTP 200. */
    private const NOT_FOUND_CODES = [6, 21, 34];

    private readonly Closure $sleep;

    /**
     * @param (Closure(int): void)|null $sleep Waits the given number of seconds.
     */
    public function __construct(
        private readonly CURLRequest $http,
        private readonly Metadata $config,
        private readonly LoggerInterface $logger,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @param string                    $path  Relative to the API base URL, for example "movie/11".
     * @param array<string, int|string> $query
     *
     * @return array<array-key, mixed>
     *
     * @throws MetadataException
     */
    public function get(string $path, array $query = []): array
    {
        if ($this->config->tmdbToken === '') {
            throw new AuthenticationException('No TMDB token is configured (pms.tmdbToken).');
        }

        for ($attempt = 1; ; $attempt++) {
            $retryAfter = null;

            try {
                $response = $this->send($path, $query);
                $status   = $response->getStatusCode();

                if ($status !== 429 && $status !== 408 && $status < 500) {
                    return $this->decode($path, $response);
                }

                $reason     = "HTTP {$status}";
                $retryAfter = $this->retryAfter($response);
                $failure    = $status === 429
                    ? new RateLimitedException($retryAfter)
                    : new ProviderUnavailableException("TMDB failed with {$reason} for {$path}.");
            } catch (HTTPException $e) {
                // cURL's message holds an error number and text, no headers.
                $reason  = $e->getMessage();
                $failure = new ProviderUnavailableException("TMDB is unreachable for {$path}: {$reason}");
            }

            $wait = $retryAfter ?? 2 ** ($attempt - 1);

            if ($attempt >= $this->config->maxAttempts || $wait > $this->config->maxRetryWaitSeconds) {
                $this->logger->warning("TMDB request {$path} gave up after {$attempt} attempt(s): {$reason}");

                throw $failure;
            }

            $this->logger->info("TMDB request {$path} failed ({$reason}); retrying in {$wait} s.");
            ($this->sleep)($wait);
        }
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['apiBaseUrl' => $this->config->apiBaseUrl];
    }

    /**
     * @param array<string, int|string> $query
     */
    private function send(string $path, array $query): ResponseInterface
    {
        return $this->http->request('GET', rtrim($this->config->apiBaseUrl, '/') . '/' . $path, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->config->tmdbToken,
                'Accept'        => 'application/json',
            ],
            'query'           => $query,
            'connect_timeout' => $this->config->connectTimeoutSeconds,
            'timeout'         => $this->config->timeoutSeconds,
            'user_agent'      => 'PersonalMediaServer',
            'http_errors'     => false,
            // A redirect must never carry the credential elsewhere.
            'allow_redirects' => false,
            'verify'          => true,
            'debug'           => false,
        ]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(string $path, ResponseInterface $response): array
    {
        $status = $response->getStatusCode();

        if ($status === 401 || $status === 403) {
            throw new AuthenticationException("TMDB rejected the credential (HTTP {$status}).");
        }

        if ($status === 404) {
            throw new NotFoundException("TMDB has no record at {$path}.");
        }

        if ($status < 200 || $status >= 300) {
            throw new InvalidResponseException("TMDB answered HTTP {$status} for {$path}.");
        }

        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data) || $data === []) {
            throw new InvalidResponseException("TMDB sent no JSON object for {$path}.");
        }

        if (($data['success'] ?? null) === false) {
            if (in_array($data['status_code'] ?? null, self::NOT_FOUND_CODES, true)) {
                throw new NotFoundException("TMDB has no record at {$path}.");
            }

            throw new InvalidResponseException("TMDB reported a failure for {$path}.");
        }

        return $data;
    }

    /**
     * Retry-After in seconds or as an HTTP date. TMDB does not document the
     * header, so its absence is normal.
     */
    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $date = $value === '' ? false : strtotime($value);

        return $date === false ? null : max(0, $date - Time::now()->getTimestamp());
    }
}
