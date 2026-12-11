<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use Modules\Admin\Config\Services;

class DashboardController extends AdminController
{
    public function index(): string
    {
        $counts = Services::overview()->counts();

        return $this->page('dashboard', 'overview', lang('Admin.web.title'), [
            'setupOpen' => $counts['setup_open'],
            'accounts'  => $counts['accounts'],
            'streams'   => $counts['streams'],
            'waiting'   => $counts['waiting'],
            'failed'    => $counts['failed'],
            'problems'  => $counts['problems'],
        ]);
    }
}
