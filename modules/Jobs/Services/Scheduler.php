<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use CodeIgniter\Database\BaseConnection;
use InvalidArgumentException;
use Modules\Jobs\Config\Jobs;

/**
 * Enqueues periodic work. Called once a minute; an entry that was missed,
 * for example while the server was off, runs on the next call.
 */
final class Scheduler
{
    public const KEY_PREFIX = 'schedule:';

    public function __construct(
        private readonly BaseConnection $db,
        private readonly JobQueue $queue,
        private readonly Jobs $config,
    ) {
    }

    /**
     * @return list<string> names of the entries that were enqueued
     */
    public function enqueueDue(): array
    {
        foreach ($this->config->schedule as $name => $entry) {
            if (($entry['type'] ?? '') === '' || ($entry['everyMinutes'] ?? 0) < 1) {
                throw new InvalidArgumentException("Schedule entry '{$name}' needs a type and everyMinutes of at least 1.");
            }
        }

        $this->db->transException(true)->transStart();

        // Two schedulers started together must not both enqueue an entry.
        $this->db->query('SELECT pg_advisory_xact_lock(hashtext(?))', [$this->db->prefixTable('jobs') . ':scheduler']);

        $enqueued = [];

        foreach ($this->config->schedule as $name => $entry) {
            $key = self::KEY_PREFIX . $name;

            if ($this->ranRecently($key, $entry['everyMinutes'])) {
                continue;
            }

            $this->queue->push(
                $entry['type'],
                $entry['payload'] ?? [],
                $entry['queue'] ?? 'default',
                $entry['priority'] ?? 0,
                dedupeKey: $key,
            );
            $enqueued[] = $name;
        }

        $this->db->transComplete();

        return $enqueued;
    }

    /**
     * True while the entry's job is active, or was created less than the
     * interval ago. Whole minutes are compared, so that a cron start a moment
     * earlier than the previous one does not postpone the entry by a minute.
     */
    private function ranRecently(string $key, int $everyMinutes): bool
    {
        return $this->db->query(
            'SELECT 1 FROM ' . $this->db->prefixTable('jobs') . "
             WHERE dedupe_key = ? AND (
                 status IN ('queued', 'running')
                 OR date_trunc('minute', created_at) > date_trunc('minute', now()) - make_interval(mins => ?)
             )
             LIMIT 1",
            [$key, $everyMinutes],
        )->getRowArray() !== null;
    }
}
