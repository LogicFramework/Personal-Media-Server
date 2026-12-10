<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Jobs\Services\Job;
use Modules\Jobs\Services\JobStatus;

/**
 * Background jobs and scan results; retry and cancel (ADM-03).
 */
class JobController extends AdminController
{
    private const PER_PAGE = 25;
    private const SCANS    = 20;

    public function index(): string
    {
        $query  = $this->request->getGet('status');
        $status = is_string($query) ? JobStatus::tryFrom($query) : null;
        $page   = $this->request->getGet('page');
        $page   = is_string($page) && ctype_digit($page) ? max(1, min(100000, (int) $page)) : 1;

        $counts = service('jobMonitor')->counts();
        $total  = $status === null ? array_sum($counts) : $counts[$status->value];

        $activity = service('activity');
        $names    = $activity->libraryNames();
        $jobs     = array_map(static fn (array $entry): array => $entry + [
            'name'    => $activity->jobName($entry['job']->type),
            'details' => $activity->jobDetails($entry['job']->payload, $names),
        ], service('jobMonitor')->page($status, $page, self::PER_PAGE));

        return $this->page('jobs', 'jobs', lang('Admin.jobs.title'), [
            'jobs'    => $jobs,
            'counts'  => $counts,
            'status'  => $status,
            'number'  => $page,
            'hasMore' => $page * self::PER_PAGE < $total,
            'scans'   => service('scanHistory')->recent(self::SCANS),
            'activity' => $activity->snapshot(),
        ]);
    }

    /**
     * What the server is doing now, for the indicator in the page header and the
     * live panel of this page. The panel is rendered here so that its text is
     * escaped in one place.
     */
    public function status(): ResponseInterface
    {
        // The counts of the panel are only computed when the panel is open.
        if ($this->request->getGet('panel') === '1') {
            $activity = service('activity')->snapshot();
            $body     = [
                'state'   => $activity['state'],
                'summary' => $activity['summary'],
                'panel'   => view('Modules\Admin\Views\activity_panel', ['activity' => $activity], ['saveData' => false]),
            ];
        } else {
            $body = service('activity')->glance();
        }

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($body);
    }

    public function retry(int $id): RedirectResponse
    {
        $job = $this->find($id);

        if (! service('jobQueue')->retry($id)) {
            return $this->failed('/admin/jobs', lang('Admin.jobs.notRetried'));
        }

        $this->record('job.retried', $job);

        return $this->done('/admin/jobs', lang('Admin.jobs.retried'));
    }

    public function cancel(int $id): RedirectResponse
    {
        $job = $this->find($id);

        if (! service('jobQueue')->cancel($id)) {
            return $this->failed('/admin/jobs', lang('Admin.jobs.notCancelled'));
        }

        $this->record('job.cancelled', $job);

        return $this->done('/admin/jobs', lang('Admin.jobs.cancelled'));
    }

    private function find(int $id): Job
    {
        return service('jobQueue')->find($id) ?? throw PageNotFoundException::forPageNotFound();
    }

    private function record(string $event, Job $job): void
    {
        service('auditLog')->record($event, $this->actorId(), address: $this->address(), context: ['job' => $job->id, 'type' => $job->type]);
    }
}
