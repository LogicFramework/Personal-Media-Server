<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

/**
 * What the fetcher remembers about each host between requests: when it last
 * asked, how many requests today, a back-off, a block and the robots.txt it read.
 * `MemoryHostLedger` for tests, `DatabaseHostLedger` (table `source_hosts`) in use.
 */
interface HostLedger
{
    public function lastRequestAt(string $host): int;

    /**
     * Counts a request for the UTC day of $now. Only a paced request (a page, not
     * robots.txt) restarts the minimum delay.
     */
    public function recordRequest(string $host, int $now, bool $paced): void;

    public function requestsOnDay(string $host, string $day): int;

    /** The time before which nothing may be requested (0 when free). */
    public function notBefore(string $host): int;

    public function backOffUntil(string $host, int $time): void;

    public function blockedReason(string $host): ?string;

    public function block(string $host, string $reason): void;

    /** An administrator reviewed the host. */
    public function unblock(string $host): void;

    /**
     * @return array{text: string, fetchedAt: int}|null the robots.txt as read; absent files are stored as an empty text
     */
    public function robots(string $host): ?array;

    public function storeRobots(string $host, string $text, int $fetchedAt): void;
}
