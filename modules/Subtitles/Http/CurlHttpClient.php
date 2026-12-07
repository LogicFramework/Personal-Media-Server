<?php

declare(strict_types=1);

namespace Modules\Subtitles\Http;

/**
 * GET over HTTPS with cURL, to a fixed list of hosts (SSRF guard): other hosts,
 * other schemes, ports, user information and redirects are refused.
 */
final class CurlHttpClient implements HttpClient
{
    /**
     * @param list<string> $allowedHosts exact host names
     */
    public function __construct(
        private readonly array $allowedHosts,
        private readonly float $connectTimeout,
        private readonly float $timeout,
    ) {
    }

    public function get(string $url, array $headers, int $maxBytes): HttpResponse
    {
        $parts = parse_url($url);

        if (
            ! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! in_array(strtolower($parts['host'] ?? ''), $this->allowedHosts, true)
        ) {
            throw new HttpException(HttpException::FORBIDDEN, 'The address is not one of the provider hosts.');
        }

        $body     = '';
        $received = [];
        $tooLarge = false;
        $handle   = curl_init($url);

        if ($handle === false) {
            throw new HttpException(HttpException::UNREACHABLE, 'Could not start the request.');
        }

        curl_setopt_array($handle, [
            CURLOPT_HTTPGET             => true,
            CURLOPT_HTTPHEADER          => array_map(static fn (string $name, string $value): string => $name . ': ' . $value, array_keys($headers), $headers),
            CURLOPT_USERAGENT           => 'PersonalMediaServer',
            CURLOPT_PROTOCOLS           => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS     => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION      => false,
            CURLOPT_SSL_VERIFYPEER      => true,
            CURLOPT_SSL_VERIFYHOST      => 2,
            CURLOPT_CONNECTTIMEOUT_MS   => (int) ($this->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS          => (int) ($this->timeout * 1000),
            CURLOPT_NOPROGRESS          => false,
            CURLOPT_XFERINFOFUNCTION    => static function ($h, int $expected, int $got) use (&$tooLarge, $maxBytes): int {
                $tooLarge = max($expected, $got) > $maxBytes;

                return $tooLarge ? 1 : 0;
            },
            CURLOPT_HEADERFUNCTION      => static function ($h, string $line) use (&$received): int {
                $pair = explode(':', $line, 2);

                if (count($pair) === 2) {
                    $received[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION       => static function ($h, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                $body .= $chunk;

                if (strlen($body) > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }

                return strlen($chunk);
            },
        ]);

        $ok     = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error  = curl_errno($handle);

        curl_close($handle);

        if ($tooLarge) {
            throw new HttpException(HttpException::TOO_LARGE, 'The answer is larger than allowed.');
        }

        if ($ok === false || $error !== 0) {
            throw new HttpException(HttpException::UNREACHABLE, 'The provider could not be reached (cURL error ' . $error . ').');
        }

        return new HttpResponse($status, $body, $received);
    }
}
