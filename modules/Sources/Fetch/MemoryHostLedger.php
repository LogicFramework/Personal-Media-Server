<?php

declare(strict_types=1);

namespace Modules\Sources\Fetch;

final class MemoryHostLedger implements HostLedger
{
    /** @var array<string, int> */
    private array $last = [];

    /** @var array<string, array<string, int>> */
    private array $days = [];

    /** @var array<string, int> */
    private array $until = [];

    /** @var array<string, string> */
    private array $blocked = [];

    /** @var array<string, array{robots: Robots, fetchedAt: int}> */
    private array $robots = [];

    public function lastRequestAt(string $host): int
    {
        return $this->last[$host] ?? 0;
    }

    public function recordRequest(string $host, int $now, bool $paced): void
    {
        $day = gmdate('Y-m-d', $now);

        if ($paced) {
            $this->last[$host] = $now;
        }

        $this->days[$host][$day] = ($this->days[$host][$day] ?? 0) + 1;
    }

    public function requestsOnDay(string $host, string $day): int
    {
        return $this->days[$host][$day] ?? 0;
    }

    public function notBefore(string $host): int
    {
        return $this->until[$host] ?? 0;
    }

    public function backOffUntil(string $host, int $time): void
    {
        $this->until[$host] = max($this->until[$host] ?? 0, $time);
    }

    public function blockedReason(string $host): ?string
    {
        return $this->blocked[$host] ?? null;
    }

    public function block(string $host, string $reason): void
    {
        $this->blocked[$host] = $reason;
    }

    public function unblock(string $host): void
    {
        unset($this->blocked[$host]);
    }

    public function robots(string $host): ?array
    {
        return $this->robots[$host] ?? null;
    }

    public function storeRobots(string $host, Robots $robots, int $fetchedAt): void
    {
        $this->robots[$host] = ['robots' => $robots, 'fetchedAt' => $fetchedAt];
    }
}
