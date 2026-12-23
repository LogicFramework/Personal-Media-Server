<?php

declare(strict_types=1);

namespace Modules\Jobs\Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Job queue settings. Other modules add `handlers` and `schedule` entries
 * through a `Config/Registrar.php` with a static `Jobs()` method.
 */
class Jobs extends BaseConfig
{
    /**
     * Job type => class implementing Modules\Jobs\Services\JobHandler.
     *
     * @var array<string, class-string>
     */
    public array $handlers = [];

    /**
     * Periodic work enqueued by `jobs:schedule`, keyed by a unique name.
     *
     * @var array<string, array{type: string, everyMinutes: int, queue?: string, payload?: array<string, mixed>, priority?: int}>
     */
    public array $schedule = [];

    /**
     * Job types the schedule still enqueues in the public demo (PMS_DEMO=1): only work that stays
     * on the machine. Any other entry, a new one included, waits until demo mode is off.
     *
     * @var list<string>
     */
    public array $demoTypes = ['prune_playback_sessions', 'make_thumbnails', 'find_markers', 'file_check'];

    /**
     * Total runs of a job, the first one included, unless the caller says otherwise.
     */
    public int $maxAttempts = 3;

    /**
     * Seconds before the first retry. Each further retry doubles the wait.
     */
    public int $retryBaseDelay = 30;

    public int $retryMaxDelay = 3600;

    /**
     * A running job without a heartbeat for this many seconds is recovered.
     * Handlers must call JobContext::heartbeat() more often than this.
     */
    public int $staleAfter = 300;

    /**
     * Handlers may call heartbeat() as often as they like; it writes (and
     * notices a cancellation) at most once per this many seconds.
     */
    public int $heartbeatInterval = 5;

    /**
     * Seconds an idle worker waits before looking again.
     */
    public int $pollInterval = 2;

    /**
     * Seconds between a worker's checks for stale jobs.
     */
    public int $recoverInterval = 60;

    /**
     * Days that done and cancelled jobs are kept.
     */
    public int $keepFinishedDays = 7;

    public int $keepFailedDays = 30;

    /**
     * Days that the application's log files (writable/logs) are kept; 0 keeps all.
     */
    public int $keepLogDays = 30;

    /**
     * File a running worker touches to show it is alive (Services\WorkerPresence).
     */
    public string $presenceFile = WRITEPATH . 'worker.alive';
}
