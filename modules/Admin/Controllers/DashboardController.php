<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use Modules\Admin\Config\Services;
use Modules\Admin\Health\CheckResult;
use Modules\Admin\Health\Status;
use Modules\Playback\Config\Services as PlaybackServices;

class DashboardController extends AdminController
{
    public function index(): string
    {
        $report = Services::healthReports()->latest();
        $jobs   = service('jobMonitor')->counts();

        return $this->page('dashboard', 'overview', lang('Admin.web.title'), [
            'setupOpen' => ! Services::setupChecklist()->isComplete(),
            'accounts' => count(service('accounts')->all()),
            'streams'  => count(array_filter(PlaybackServices::streamMonitor()->active(), static fn (array $s): bool => $s['inUse'])),
            'waiting'  => $jobs['queued'] + $jobs['running'],
            'failed'   => $jobs['failed'],
            'problems' => $report === null ? null : count(array_filter(
                $report['results'],
                static fn (CheckResult $result): bool => $result->status === Status::Failed,
            )),
        ]);
    }
}
