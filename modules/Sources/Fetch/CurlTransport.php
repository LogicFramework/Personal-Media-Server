<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * cURL pinned to a validated address (CURLOPT_RESOLVE): the connection goes to
 * that address while TLS and the Host header use the name.
 */
final class CurlTransport implements Transport
{
    public function __construct(
        private readonly string $userAgent,
        private readonly float $connectTimeout,
        private readonly float $timeout,
    ) {
    }

    public function get(Target $target, string $ip, array $headers, int $maxBytes, ?string $sink = null): TransportResponse
    {
        $handle = curl_init($target->url());

        if ($handle === false) {
            throw new FetchException(FetchException::FAILED, 'Could not start the request.');
        }

        $body     = '';
        $file     = null;
        $written  = 0;
        $received = [];
        $tooLarge = false;
        $address  = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        curl_setopt_array($handle, [
            CURLOPT_HTTPGET           => true,
            CURLOPT_RESOLVE           => ["{$target->host}:{$target->port}:{$address}"],
            CURLOPT_HTTPHEADER        => array_map(static fn (string $n, string $v): string => "{$n}: {$v}", array_keys($headers), $headers),
            CURLOPT_USERAGENT         => $this->userAgent,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_ENCODING          => '',
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($this->connectTimeout * 1000),
            CURLOPT_TIMEOUT_MS        => (int) ($this->timeout * 1000),
            CURLOPT_HEADERFUNCTION    => static function ($h, string $line) use (&$received): int {
                $pair = explode(':', $line, 2);

                if (count($pair) === 2) {
                    $received[strtolower(trim($pair[0]))] = trim($pair[1]);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION     => static function ($h, string $chunk) use (&$body, &$tooLarge, &$file, &$written, $maxBytes, $sink): int {
                if ($sink !== null && (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE) >= 200 && (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE) < 300) {
                    // 'x': the file must not exist; an existing one is never written over.
                    $file ??= fopen($sink, 'xb');

                    if ($file === false) {
                        return 0;
                    }

                    $written += strlen($chunk);

                    if ($written > $maxBytes) {
                        $tooLarge = true;

                        return 0;
                    }

                    return fwrite($file, $chunk) === strlen($chunk) ? strlen($chunk) : 0;
                }

                // A page that is not the file is kept only as far as the checks for refusals need it.
                if ($sink !== null && strlen($body) >= 65_536) {
                    return strlen($chunk);
                }

                $body .= $chunk;

                if ($sink === null && strlen($body) > $maxBytes) {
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

        if (is_resource($file)) {
            fclose($file);
        }

        if ($tooLarge) {
            throw new FetchException(FetchException::TOO_LARGE, 'The answer is larger than allowed.');
        }

        if ($error !== 0 || $status === 0) {
            throw new FetchException(FetchException::UNREACHABLE, 'The host could not be reached.', 600);
        }

        return new TransportResponse($status, $received, $body);
    }
}
