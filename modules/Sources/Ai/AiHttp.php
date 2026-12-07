<?php

declare(strict_types=1);

namespace Modules\Sources\Ai;

/**
 * The seam to the network for AI calls: one POST with a JSON body. Implementations
 * follow no redirect, stop reading at the byte limit and keep headers (which carry
 * the API key) out of every message and log.
 */
interface AiHttp
{
    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string}
     *
     * @throws AiException UNAVAILABLE, TOO_LARGE or NOT_ALLOWED (an address that is not the provider's)
     */
    public function post(string $url, array $headers, string $json, int $maxBytes): array;
}
