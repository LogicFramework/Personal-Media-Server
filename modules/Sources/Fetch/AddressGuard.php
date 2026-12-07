<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * Decides whether an IP address is a public one (EXTERNAL-SOURCES §4): loopback,
 * private, link-local, carrier-grade NAT, multicast, reserved, documentation and
 * cloud-metadata ranges are refused, for IPv4 and IPv6, including IPv4-mapped
 * addresses. IPv6 is accepted only inside the global unicast block 2000::/3.
 */
final class AddressGuard
{
    private const V4_REFUSED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** Inside 2000::/3: protocol assignments and Teredo, documentation, 6to4. */
    private const V6_REFUSED = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public function isPublic(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            return ! $this->inAny($packed, self::V4_REFUSED);
        }

        // ::ffff:a.b.c.d is an IPv4 address; so is the deprecated ::a.b.c.d.
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return $this->isPublic(inet_ntop(substr($packed, 12)));
        }

        return $this->inAny($packed, ['2000::/3']) && ! $this->inAny($packed, self::V6_REFUSED);
    }

    /**
     * @param list<string> $ranges
     */
    private function inAny(string $packed, array $ranges): bool
    {
        foreach ($ranges as $range) {
            [$base, $bits] = explode('/', $range);
            $network       = inet_pton($base);

            if ($network === false || strlen($network) !== strlen($packed)) {
                continue;
            }

            $bits = (int) $bits;
            $full = intdiv($bits, 8);
            $rest = $bits % 8;

            if (substr($packed, 0, $full) !== substr($network, 0, $full)) {
                continue;
            }

            if ($rest === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $rest)) & 0xFF;

            if ((ord($packed[$full]) & $mask) === (ord($network[$full]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
