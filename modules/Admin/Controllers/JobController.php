<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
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

        $list = service('jobControl')->page($status, $page, self::PER_PAGE);

        return $this->page('jobs', 'jobs', lang('Admin.jobs.title'), [
            'jobs'    => $list['jobs'],
            'counts'  => $list['counts'],
            'status'  => $status,
            'number'  => $page,
            'hasMore' => $page * self::PER_PAGE < $list['total'],
            'scans'   => service('scanHistory')->recent(self::SCANS),
            'activity' => service('activity')->snapshot(),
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
        return match (service('jobControl')->retry($this->actorId(), $id, $this->address())) {
            null    => throw PageNotFoundException::forPageNotFound(),
            false   => $this->failed('/admin/jobs', lang('Admin.jobs.notRetried')),
            default => $this->done('/admin/jobs', lang('Admin.jobs.retried')),
        };
    }

    public function retryFailed(): RedirectResponse
    {
        $result = service('jobControl')->retryFailed($this->actorId(), $this->address());

        if ($result['retried'] === 0) {
            return $this->failed('/admin/jobs?status=failed', lang('Admin.jobs.noneRetried'));
        }

        $message = lang('Admin.jobs.allRetried', [$result['retried']]);

        if ($result['left'] > 0) {
            $message .= ' ' . lang('Admin.jobs.someLeft', [$result['left']]);
        }

        return $this->done('/admin/jobs?status=failed', $message);
    }

    public function deleteFailed(): RedirectResponse
    {
        $deleted = service('jobControl')->deleteFailed($this->actorId(), $this->address());

        return $this->done('/admin/jobs?status=failed', lang('Admin.jobs.allDeleted', [$deleted]));
    }

    public function cancel(int $id): RedirectResponse
    {
        return match (service('jobControl')->cancel($this->actorId(), $id, $this->address())) {
            null    => throw PageNotFoundException::forPageNotFound(),
            false   => $this->failed('/admin/jobs', lang('Admin.jobs.notCancelled')),
            default => $this->done('/admin/jobs', lang('Admin.jobs.cancelled')),
        };
    }
}
