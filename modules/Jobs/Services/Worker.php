<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use Closure;
use CodeIgniter\Database\BaseConnection;
use Modules\Jobs\Config\Jobs;
use Modules\Jobs\Services\Exceptions\JobCancelled;
use Modules\Jobs\Services\Exceptions\JobInterrupted;
use Modules\Jobs\Services\Exceptions\JobPostponed;
use Modules\Jobs\Services\Exceptions\PermanentJobFailure;
use Modules\Jobs\Services\Exceptions\ReservationLost;
use RuntimeException;
use Throwable;

/**
 * Runs jobs one at a time. The queue it is given should use its own
 * connection, so that a handler's transaction cannot hide heartbeats or
 * undo the job's result.
 */
final class Worker
{
    /** Name of the worker's own database connection (a PostgreSQL application name; it is gone with PostgreSQL). */
    public const CONNECTION_NAME = 'pms-jobs-worker';

    /**
     * @param BaseConnection $handlerConnection the connection handlers work on, cleaned up after each job
     */
    public function __construct(
        private readonly JobQueue $queue,
        private readonly Jobs $config,
        private readonly BaseConnection $handlerConnection,
        private readonly ?WorkerPresence $presence = null,
    ) {
    }

    /**
     * Works until told to stop. The job in hand is always finished or handed
     * back before returning.
     *
     * @param list<string>              $queues
     * @param Closure(): bool           $stopRequested
     * @param Closure(JobOutcome): void $report
     * @param int                       $maxJobs       0 for no limit
     *
     * @return int number of jobs processed
     */
    public function run(
        array $queues,
        Closure $stopRequested,
        Closure $report,
        bool $stopWhenEmpty = false,
        int $maxJobs = 0,
        ?int $pollInterval = null,
    ): int {
        $pollInterval ??= $this->config->pollInterval;
        $processed      = 0;
        $nextRecovery   = 0.0;

        while (! $stopRequested()) {
            $this->presence?->beat();

            if (microtime(true) >= $nextRecovery) {
                $this->queue->recoverStale();
                $nextRecovery = microtime(true) + $this->config->recoverInterval;
            }

            $outcome = $this->runNext($queues, $stopRequested);

            if ($outcome === null) {
                if ($stopWhenEmpty) {
                    break;
                }

                // A signal ends the sleep early.
                sleep(max(1, $pollInterval));

                continue;
            }

            $this->presence?->beat();
            $report($outcome);

            if (++$processed === $maxJobs) {
                break;
            }
        }

        return $processed;
    }

    /**
     * @param list<string>    $queues
     * @param Closure(): bool $stopRequested
     *
     * @return JobOutcome|null null when no job was due
     */
    public function runNext(array $queues, Closure $stopRequested): ?JobOutcome
    {
        $job = $this->queue->reserve($queues);

        return $job === null ? null : new JobOutcome($job, $this->process($job, $stopRequested));
    }

    /**
     * @param Closure(): bool $stopRequested
     */
    private function process(Job $job, Closure $stopRequested): ?JobStatus
    {
        $failure = null;

        try {
            $this->handler($job->type)->handle(
                $job->payload,
                new JobContext($this->queue, $job, $this->config->heartbeatInterval, $stopRequested),
            );
        } catch (Throwable $e) {
            $failure = $e;
        }

        // Before the result is recorded, so that nothing stays locked or pending.
        if ($this->resetHandlerConnection() && $failure === null) {
            $failure = new RuntimeException('The handler left a transaction open; its changes were rolled back.');
        }

        if ($failure === null) {
            return $this->queue->complete($job);
        }

        if ($failure instanceof JobCancelled) {
            return $this->queue->markCancelled($job);
        }

        if ($failure instanceof JobInterrupted) {
            return $this->queue->release($job);
        }

        if ($failure instanceof JobPostponed) {
            return $this->queue->release($job, $failure->delaySeconds);
        }

        if ($failure instanceof ReservationLost) {
            log_message('warning', 'Job {id} ({type}) was taken from this worker.', ['id' => $job->id, 'type' => $job->type]);

            return null;
        }

        $error = $failure::class . ': ' . $failure->getMessage();

        // The payload is left out of the log on purpose.
        log_message('error', 'Job {id} ({type}) attempt {attempt} failed: {error}', [
            'id'      => $job->id,
            'type'    => $job->type,
            'attempt' => $job->attempts,
            'error'   => $error,
        ]);

        return $this->queue->fail($job, $error, $failure instanceof PermanentJobFailure);
    }

    private function handler(string $type): JobHandler
    {
        $class = $this->config->handlers[$type] ?? null;

        if ($class === null || ! is_subclass_of($class, JobHandler::class)) {
            throw new PermanentJobFailure('No handler is registered for this job type.');
        }

        return new $class();
    }

    /**
     * Rolls back a transaction that a handler left open.
     *
     * @return bool whether there was one
     */
    private function resetHandlerConnection(): bool
    {
        $open = $this->handlerConnection->transDepth > 0;

        while ($this->handlerConnection->transDepth > 0 && $this->handlerConnection->transRollback()) {
            // Once per level of nesting.
        }

        $this->handlerConnection->resetTransStatus();

        return $open;
    }
}
