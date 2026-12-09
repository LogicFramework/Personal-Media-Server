<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use Modules\Admin\Config\Services;

/**
 * The checklist after the first administrator is created: media folders, a library,
 * the worker, optional TMDB, and the health check. It changes nothing itself.
 */
class SetupController extends AdminController
{
    public function index(): string
    {
        return $this->page('setup', 'setup', lang('Admin.setup.title'), [
            'state' => Services::setupChecklist()->state(),
        ]);
    }
}
