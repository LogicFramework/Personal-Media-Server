<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * Looks a host name up. The fetcher connects to an address it validated from
 * this answer and never asks again (no second lookup, so no DNS rebinding).
 */
interface Resolver
{
    /**
     * @return list<string> IPv4 and IPv6 addresses, empty when the name is unknown
     */
    public function resolve(string $host): array;
}
