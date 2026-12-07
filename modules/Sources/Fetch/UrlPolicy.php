<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * Which addresses may be requested at all (EXTERNAL-SOURCES §4): http and https,
 * ports 80 and 443 unless the administrator added one for the source, no
 * credentials, and only hosts of the source. A host is compared as written, in
 * lower case; a name with an IP address in it is refused outright.
 */
final class UrlPolicy
{
    /**
     * @param list<string> $allowedHosts exact host names of the source
     * @param list<int>    $extraPorts   ports the administrator added for the source
     *
     * @throws FetchException
     */
    public function check(string $url, array $allowedHosts, array $extraPorts = []): Target
    {
        if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $url) === 1) {
            throw new FetchException(FetchException::URL_REFUSED, 'The address has characters that are not allowed.');
        }

        $parts  = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new FetchException(FetchException::URL_REFUSED, 'Only http and https addresses with a host are accepted.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new FetchException(FetchException::URL_REFUSED, 'Addresses with credentials are refused.');
        }

        // Literal IP addresses are never a source host, whatever the list says.
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || ! in_array($host, array_map('strtolower', $allowedHosts), true)) {
            throw new FetchException(FetchException::URL_REFUSED, 'The host is not one of the source hosts.');
        }

        $default = $scheme === 'https' ? 443 : 80;
        $port    = (int) ($parts['port'] ?? $default);

        if (! in_array($port, [80, 443, ...$extraPorts], true)) {
            throw new FetchException(FetchException::URL_REFUSED, 'The port is not allowed for this source.');
        }

        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];

        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }

        return new Target($scheme, $host, $port, $path);
    }
}
