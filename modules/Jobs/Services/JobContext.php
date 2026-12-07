<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

use Closure;
use Modules\Jobs\Services\Exceptions\JobCancelled;
use Modules\Jobs\Services\Exceptions\JobInterrupted;
use Modules\Jobs\Services\Exceptions\JobPostponed;
use Modules\Jobs\Services\Exceptions\ReservationLost;

/**
 * What a running handler can tell and ask the queue.
 */
final class JobContext
{
    private float $lastWrite;
    private int $progress = 0;
    private ?string $note   = null;

    /**
     * @param Closure(): bool $stopRequested
     */
    public function __construct(
        private readonly JobQueue $queue,
        public readonly Job $job,
        private readonly int $heartbeatInterval,
        private readonly Closure $stopRequested,
    ) {
        $this->lastWrite = microtime(true);
    }

    /**
     * Call regularly during long work. Cheap enough for tight loops.
     *
     * @throws JobCancelled    when cancellation was requested
     * @throws ReservationLost when the job was recovered and is no longer ours
     */
    public function heartbeat(): void
    {
        if (microtime(true) - $this->lastWrite >= $this->heartbeatInterval) {
            $this->write();
        }
    }

    /**
     * Reports progress in percent. Also counts as a heartbeat.
     *
     * @throws JobCancelled
     * @throws ReservationLost
     */
    public function progress(int $percent): void
    {
        $percent = max(0, min(100, $percent));

        if ($percent === $this->progress) {
            $this->heartbeat();

            return;
        }

        $this->progress = $percent;
        $this->write();
    }

    /**
     * What the job is doing, in a few words an administrator can read; stored
     * with the next heartbeat. Cheap enough for tight loops.
     */
    public function note(string $note): void
    {
        $this->note = $note;
    }

    /**
     * True once the worker was told to stop. Short jobs can ignore this and
     * finish; long ones should save their place and call interrupt().
     */
    public function isStopRequested(): bool
    {
        return ($this->stopRequested)();
    }

    /**
     * Gives the job back to the queue without using up an attempt.
     *
     * @throws JobInterrupted
     */
    public function interrupt(): never
    {
        throw new JobInterrupted();
    }

    /**
     * Gives the job back to the queue, to run again after the delay, without
     * using up an attempt.
     *
     * @throws JobPostponed
     */
    public function postpone(int $delaySeconds): never
    {
        throw new JobPostponed(max(1, $delaySeconds));
    }

    private function write(): void
    {
        $cancelRequested = $this->queue->heartbeat($this->job, $this->progress, $this->note);
        $this->note      = null;
        $this->lastWrite = microtime(true);

        if ($cancelRequested === null) {
            throw new ReservationLost();
        }

        if ($cancelRequested) {
            throw new JobCancelled();
        }
    }
}
