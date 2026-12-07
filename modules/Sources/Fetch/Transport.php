<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * One GET to one validated IP address. Implementations follow no redirect, verify
 * TLS against the host name, stop reading at the byte limit (counted after
 * decompression) and never touch another address than the one given.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     * @param string|null           $sink    when set, the body of a 2xx answer is written to this new file instead of being returned
     *                                       (the file is created, never opened over an existing one); the returned body is empty
     *
     * @throws FetchException TOO_LARGE, UNREACHABLE or FAILED
     */
    public function get(Target $target, string $ip, array $headers, int $maxBytes, ?string $sink = null): TransportResponse;
}
