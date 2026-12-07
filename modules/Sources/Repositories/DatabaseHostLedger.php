<?php

declare(strict_types=1);

namespace Modules\Sources\Repositories;

use Modules\Library\Repositories\Repository;
use Modules\Sources\Fetch\HostLedger;

/**
 * What the fetcher remembers about each host, kept across jobs and restarts.
 */
final class DatabaseHostLedger extends Repository implements HostLedger
{
    public function lastRequestAt(string $host): int
    {
        return (int) ($this->state($host)['last_request_at'] ?? 0);
    }

    public function recordRequest(string $host, int $now, bool $paced): void
    {
        $day = gmdate('Y-m-d', $now);

        $this->execute(
            'INSERT INTO ' . $this->table('source_hosts') . ' (host, last_request_at, day, day_requests) VALUES (?, ?, ?, 1)
             ON CONFLICT (host) DO UPDATE SET
                 last_request_at = CASE WHEN ?::boolean THEN EXCLUDED.last_request_at ELSE ' . $this->table('source_hosts') . '.last_request_at END,
                 day_requests = CASE WHEN ' . $this->table('source_hosts') . '.day = EXCLUDED.day THEN ' . $this->table('source_hosts') . '.day_requests + 1 ELSE 1 END,
                 day = EXCLUDED.day',
            [$host, $paced ? $now : 0, $day, $paced ? 'true' : 'false'],
        );
    }

    public function requestsOnDay(string $host, string $day): int
    {
        $state = $this->state($host);

        return $state !== null && $state['day'] === $day ? (int) $state['day_requests'] : 0;
    }

    public function notBefore(string $host): int
    {
        return (int) ($this->state($host)['not_before'] ?? 0);
    }

    public function backOffUntil(string $host, int $time): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('source_hosts') . ' (host, not_before) VALUES (?, ?)
             ON CONFLICT (host) DO UPDATE SET not_before = GREATEST(' . $this->table('source_hosts') . '.not_before, EXCLUDED.not_before)',
            [$host, $time],
        );
    }

    public function blockedReason(string $host): ?string
    {
        return $this->state($host)['blocked_reason'] ?? null;
    }

    public function block(string $host, string $reason): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('source_hosts') . ' (host, blocked_reason) VALUES (?, ?)
             ON CONFLICT (host) DO UPDATE SET blocked_reason = EXCLUDED.blocked_reason',
            [$host, $reason],
        );
    }

    public function unblock(string $host): void
    {
        $this->execute('UPDATE ' . $this->table('source_hosts') . ' SET blocked_reason = NULL, not_before = 0 WHERE host = ?', [$host]);
    }

    public function robots(string $host): ?array
    {
        $state = $this->state($host);

        if ($state === null || $state['robots_text'] === null) {
            return null;
        }

        return ['text' => (string) $state['robots_text'], 'fetchedAt' => (int) $state['robots_fetched_at']];
    }

    public function storeRobots(string $host, string $text, int $fetchedAt): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('source_hosts') . ' (host, robots_text, robots_fetched_at) VALUES (?, ?, ?)
             ON CONFLICT (host) DO UPDATE SET robots_text = EXCLUDED.robots_text, robots_fetched_at = EXCLUDED.robots_fetched_at',
            [$host, $text, $fetchedAt],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function state(string $host): ?array
    {
        return $this->row('SELECT * FROM ' . $this->table('source_hosts') . ' WHERE host = ?', [$host]);
    }
}
