<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;

/** Room on the disks, the size of what PMS keeps, and the alerts by email. */
class ServerController extends AdminController
{
    public function index(): string
    {
        $resources = service('serverResources');

        return $this->page('server', 'server', lang('Admin.server.title'), [
            'disks'  => $resources->disks(),
            'sizes'  => $resources->sizes(),
            'alerts' => service('adminAlerts')->isEnabled(),
            'mail'   => service('mailSettings')->isConfigured(),
        ]);
    }

    public function clean(): RedirectResponse
    {
        $done = service('serverResources')->clearFinishedStreams();
        service('auditLog')->record('server.cache_cleaned', $this->actorId(), address: $this->address(), context: ['removed' => $done['removed'], 'bytes' => $done['bytes']]);

        return $this->done('/admin/server', lang('Admin.server.cleaned', [$done['removed'], number_format($done['bytes'] / 1_048_576, 1, '.', '')]));
    }

    public function alerts(): RedirectResponse
    {
        service('adminAlerts')->setEnabled($this->field('enabled') === '1');

        return $this->done('/admin/server', lang('Admin.update.saved'));
    }
}
