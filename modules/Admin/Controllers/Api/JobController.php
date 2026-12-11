<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use App\Support\Problem;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Jobs\Services\JobStatus;
use Modules\Library\Controllers\Api\ManagementController;

/**
 * Background jobs, scan results and what the server is doing; retry and cancel
 * (ADM-03). A job's payload and reservation stay on the server.
 */
class JobController extends ManagementController
{
    private const SCANS = 20;

    public function index(): ResponseInterface
    {
        $query            = $this->request->getGet('status');
        $status           = is_string($query) ? JobStatus::tryFrom($query) : null;
        [$page, $perPage] = $this->paging();
        $list             = service('jobControl')->page($status, $page, $perPage);

        $data = array_map(fn (array $entry): array => [
            'id'               => $entry['job']->id,
            'type'             => $entry['job']->type,
            'name'             => $entry['name'],
            'details'          => $entry['details'],
            'status'           => $entry['job']->status->value,
            'progress'         => $entry['job']->progress,
            'attempts'         => $entry['job']->attempts,
            'max_attempts'     => $entry['job']->maxAttempts,
            'cancel_requested' => $entry['job']->cancelRequested,
            'error'            => $entry['job']->error,
            'created_at'       => $this->iso($entry['createdAt']),
            'updated_at'       => $this->iso($entry['updatedAt']),
        ], $list['jobs']);

        return $this->paged($data, $page, $perPage, $list['total'], ['counts' => $list['counts']]);
    }

    /** The newest scans, in one page. */
    public function scans(): ResponseInterface
    {
        $data = array_map(fn (array $run): array => [
            'id'            => (int) $run['id'],
            'library_id'    => (int) $run['library_id'],
            'library_name'  => (string) $run['library_name'],
            'kind'          => $run['kind'],
            'status'        => $run['status'],
            'started_at'    => $this->iso((int) $run['started_epoch']),
            'files_seen'    => (int) $run['files_seen'],
            'files_added'   => (int) $run['files_added'],
            'files_changed' => (int) $run['files_changed'],
            'files_moved'   => (int) $run['files_moved'],
            'files_missing' => (int) $run['files_missing'],
            'errors'        => (int) $run['errors'],
            'message'       => $run['message'],
        ], service('scanHistory')->recent(self::SCANS));

        return $this->paged($data, 1, count($data), count($data));
    }

    /** With `glance=1` only the state and one line about it: no library is counted. */
    public function activity(): ResponseInterface
    {
        $body = $this->request->getGet('glance') === '1' ? service('activity')->glance() : $this->snapshot();

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($body);
    }

    public function retry(string $id): ResponseInterface
    {
        return $this->changed(
            service('jobControl')->retry((int) $this->account()->id, $this->id($id), $this->request->getIPAddress()),
            'job_not_retriable',
            lang('Admin.jobs.notRetried'),
        );
    }

    public function cancel(string $id): ResponseInterface
    {
        return $this->changed(
            service('jobControl')->cancel((int) $this->account()->id, $this->id($id), $this->request->getIPAddress()),
            'job_not_cancellable',
            lang('Admin.jobs.notCancelled'),
        );
    }

    private function changed(?bool $done, string $code, string $refusal): ResponseInterface
    {
        return match ($done) {
            null    => Problem::response(404, 'not_found', lang('Admin.jobs.unknown')),
            false   => Problem::response(409, $code, $refusal),
            default => $this->noContent(),
        };
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        $activity = service('activity')->snapshot();

        return [
            'state'     => $activity['state'],
            'summary'   => $activity['summary'],
            'processes' => $activity['processes'],
            'running'   => array_map(static fn (array $job): array => [
                'id'          => $job['id'],
                'label'       => $job['label'],
                'progress'    => $job['progress'],
                'running_for' => $job['runningFor'],
                'last_sign'   => $job['lastSign'],
                'doing'       => $job['doing'],
                'quiet'       => $job['quiet'],
                'stalled'     => $job['stalled'],
            ], $activity['running']),
            'waiting'    => $activity['waiting'],
            'waiting_by' => $activity['waitingBy'],
            'recent'     => $activity['recent'],
            'libraries'  => $activity['libraries'],
        ];
    }
}
