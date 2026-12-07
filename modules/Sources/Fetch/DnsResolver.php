<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

final class DnsResolver implements Resolver
{
    public function resolve(string $host): array
    {
        $found = [];

        foreach ((@dns_get_record($host, DNS_A | DNS_AAAA) ?: []) as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $found[] = $address;
            }
        }

        return array_values(array_unique($found));
    }
}
