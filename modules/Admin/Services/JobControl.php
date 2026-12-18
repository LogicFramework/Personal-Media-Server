<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use Closure;
use Modules\Identity\Services\AuditLog;
use Modules\Jobs\Services\Job;
use Modules\Jobs\Services\JobMonitor;
use Modules\Jobs\Services\JobQueue;
use Modules\Jobs\Services\JobStatus;

/**
 * Background jobs as an administrator reads, retries and cancels them
 * (ADM-03). Callers check that the one asking is an administrator.
 */
class JobControl
{
    public function __construct(
        private readonly JobQueue $queue,
        private readonly JobMonitor $monitor,
        private readonly Activity $activity,
        private readonly AuditLog $audit,
    ) {
    }

    /**
     * Newest first, with what each job does put into words.
     *
     * @return array{
     *     jobs: list<array{job: Job, createdAt: int, updatedAt: int, name: string, details: list<string>}>,
     *     total: int,
     *     counts: array<string, int>
     * } total is of the status asked for, counts are of every status
     */
    public function page(?JobStatus $status, int $page, int $perPage): array
    {
        $counts = $this->monitor->counts();
        $names  = $this->activity->libraryNames();
        $jobs   = array_map(fn (array $entry): array => $entry + [
            'name'    => $this->activity->jobName($entry['job']->type),
            'details' => $this->activity->jobDetails($entry['job']->payload, $names),
        ], $this->monitor->page($status, $page, $perPage));

        return [
            'jobs'   => $jobs,
            'total'  => $status === null ? array_sum($counts) : $counts[$status->value],
            'counts' => $counts,
        ];
    }

    /**
     * @return bool|null null when there is no such job, false when it cannot be retried
     */
    public function retry(int $actorId, int $jobId, ?string $address): ?bool
    {
        return $this->change('job.retried', $this->queue->retry(...), $actorId, $jobId, $address);
    }

    /**
     * @return bool|null null when there is no such job, false when it cannot be cancelled
     */
    public function cancel(int $actorId, int $jobId, ?string $address): ?bool
    {
        return $this->change('job.cancelled', $this->queue->cancel(...), $actorId, $jobId, $address);
    }

    /**
     * Queues every failed job again. Of failed jobs doing the same work only
     * one can wait in the queue; the others stay failed.
     *
     * @return array{retried: int, left: int}
     */
    public function retryFailed(int $actorId, ?string $address): array
    {
        $ids     = $this->queue->failedIds();
        $retried = count(array_filter($ids, fn (int $id): bool => $this->queue->retry($id)));

        if ($retried > 0) {
            $this->audit->record('jobs.failed_retried', $actorId, address: $address, context: ['count' => $retried]);
        }

        return ['retried' => $retried, 'left' => count($ids) - $retried];
    }

    /**
     * Deletes the failed jobs; the last run of a schedule entry stays.
     *
     * @return int number of jobs deleted
     */
    public function deleteFailed(int $actorId, ?string $address): int
    {
        $deleted = $this->queue->deleteFailed();

        if ($deleted > 0) {
            $this->audit->record('jobs.failed_deleted', $actorId, address: $address, context: ['count' => $deleted]);
        }

        return $deleted;
    }

    /**
     * @param Closure(int): bool $change
     */
    private function change(string $event, Closure $change, int $actorId, int $jobId, ?string $address): ?bool
    {
        $job = $this->queue->find($jobId);

        if ($job === null) {
            return null;
        }

        if (! $change($jobId)) {
            return false;
        }

        $this->audit->record($event, $actorId, address: $address, context: ['job' => $job->id, 'type' => $job->type]);

        return true;
    }
}
