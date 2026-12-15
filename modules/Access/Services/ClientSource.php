<?php

declare(strict_types=1);

namespace Modules\Access\Services;

/**
 * What a rate limit counts as one caller: an IPv4 address, or the /64 network of an IPv6 address,
 * since one host can use any address in its /64.
 */
final class ClientSource
{
    public static function of(string $address): string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $address;
        }

        $packed = (string) inet_pton($address);

        // An IPv4 address written as IPv6 is still that one address.
        return str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")
            ? $address
            : bin2hex(substr($packed, 0, 8)) . '/64';
    }
}
