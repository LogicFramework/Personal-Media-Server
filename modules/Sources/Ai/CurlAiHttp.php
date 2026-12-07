<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * cURL for AI calls. Two modes: a cloud provider (https, one fixed host, no port)
 * and an endpoint the administrator configured, such as a local Ollama (http or
 * https, private addresses allowed because the address never comes from a page).
 */
final class CurlAiHttp implements AiHttp
{
    private function __construct(
        private readonly ?string $cloudHost,
        private readonly float $connectTimeout,
        private readonly float $timeout,
    ) {
    }

    public static function cloud(string $host, float $connectTimeout = 5.0, float $timeout = 120.0): self
    {
        return new self(strtolower($host), $connectTimeout, $timeout);
    }

    public static function endpoint(float $connectTimeout = 5.0, float $timeout = 300.0): self
    {
        return new self(null, $connectTimeout, $timeout);
    }

    public function post(string $url, array $headers, string $json, int $maxBytes): array
    {
        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower((string) ($parts['host'] ?? ''));

        $allowed = is_array($parts) && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass'])
            && ($this->cloudHost === null ? in_array($scheme, ['http', 'https'], true) : ($scheme === 'https' && $host === $this->cloudHost && ! isset($parts['port'])));

        if (! $allowed) {
            throw new AiException(AiException::NOT_ALLOWED, 'The address is not one of the provider.');
        }

        $body     = '';
        $tooLarge = false;
        $handle   = curl_init($url);

        if ($handle === false) {
            throw new AiException(AiException::UNAVAILABLE, 'The request could not be started.');
        }

        curl_setopt_array($handle, [
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => $json,
            CURLOPT_HTTPHEADER        => [...array_map(static fn (string $n, string $v): string => "{$n}: {$v}", array_keys($headers), $headers), 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_USERAGENT         => 'PersonalMediaServer',
            CURLOPT_PROTOCOLS         => $this->cloudHost === null ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS        => (int) ($this->timeout * 1000),
            CURLOPT_WRITEFUNCTION     => static function ($h, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                $body .= $chunk;

                if (strlen($body) > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }

                return strlen($chunk);
            },
        ]);

        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error  = curl_errno($handle);
        curl_close($handle);

        if ($tooLarge) {
            throw new AiException(AiException::TOO_LARGE, 'The answer is larger than allowed.');
        }

        if ($error !== 0 || $status === 0) {
            throw new AiException(AiException::UNAVAILABLE, 'The provider could not be reached.');
        }

        return ['status' => $status, 'body' => $body];
    }
}
