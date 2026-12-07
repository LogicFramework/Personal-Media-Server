<?php

declare(strict_types=1);

namespace Modules\Subtitles\Http;

/**
 * The one seam to the network. Implementations must talk HTTPS to the hosts they
 * were given only, follow no redirect, and stop reading at the byte limit.
 */
interface HttpClient
{
    /**
     * @param array<string, string> $headers
     *
     * @throws HttpException when the host is not allowed, the transfer fails or the body is too large
     */
    public function get(string $url, array $headers, int $maxBytes): HttpResponse;
}
