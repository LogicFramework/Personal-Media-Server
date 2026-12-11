<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Admin\Config\Services;

/**
 * The health check recorded by the worker (ADM-05). Nothing here runs a program.
 */
class HealthController extends AdminController
{
    public function index(): string
    {
        $reports = Services::healthReports();

        return $this->page('health', 'health', lang('Admin.health.title'), [
            'report'    => $reports->latest(),
            'requested' => $reports->isRequested(),
            'worker'    => $reports->isWorkerConnected(),
        ]);
    }

    public function run(): RedirectResponse
    {
        $queued = Services::healthReports()->requestBy($this->actorId(), $this->address());

        return $this->done('/admin/health', lang($queued ? 'Admin.health.queued' : 'Admin.health.already'));
    }
}
