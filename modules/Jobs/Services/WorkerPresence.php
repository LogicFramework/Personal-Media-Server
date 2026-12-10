<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use Modules\Jobs\Config\Jobs;

/**
 * How anything else can tell that a job worker is running (ADR-18). A worker touches a
 * file every time it looks for work and after every job; while a long job runs, its
 * heartbeat in the jobs table says the same. This works across containers that share
 * `writable/` and does not depend on the database knowing its connections.
 */
final class WorkerPresence
{
    /** Seconds without a sign of life after which a worker counts as gone. */
    private const MIN_WINDOW = 60;

    public function __construct(private readonly Jobs $config)
    {
    }

    /**
     * The mark a worker of these queues leaves; null when it leaves none. Only a worker of the
     * `default` queue counts: a second one for a single queue would otherwise hide that the one
     * running everything else is gone.
     *
     * @param list<string> $queues
     */
    public static function forQueues(array $queues, Jobs $config): ?self
    {
        return in_array('default', $queues, true) ? new self($config) : null;
    }

    /** Called by the worker; failing to write must never stop it. */
    public function beat(): void
    {
        @touch($this->config->presenceFile);
    }

    public function isAlive(BaseConnection $db): bool
    {
        $window = max(self::MIN_WINDOW, 3 * $this->config->pollInterval);

        clearstatcache(true, $this->config->presenceFile);
        $seen = @filemtime($this->config->presenceFile);

        if ($seen !== false && time() - $seen <= $window) {
            return true;
        }

        $jobs = $db->prefixTable('jobs');

        return $db->query(
            "SELECT 1 AS alive FROM {$jobs} WHERE status = 'running' AND heartbeat_at >= " . Dialect::of($db)->nowMinus('seconds') . ' LIMIT 1',
            [$window],
        )->getRowArray() !== null;
    }
}
