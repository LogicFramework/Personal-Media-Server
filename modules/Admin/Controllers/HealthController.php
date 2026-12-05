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
        if (! Services::healthReports()->request()->created) {
            return $this->done('/admin/health', lang('Admin.health.already'));
        }

        service('auditLog')->record('health.requested', $this->actorId(), address: $this->address());

        return $this->done('/admin/health', lang('Admin.health.queued'));
    }
}
