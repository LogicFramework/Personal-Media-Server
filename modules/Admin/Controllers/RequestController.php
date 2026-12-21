<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;

/** What members asked for, and the answer. */
class RequestController extends AdminController
{
    public function index(): string
    {
        return $this->page('requests', 'requests', lang('Admin.requests.title'), [
            'requests' => service('titleRequests')->all(),
            'wanted'   => service('suggestionPages')->wantedByAll(),
        ]);
    }

    public function update(int $id): RedirectResponse
    {
        $ok = service('titleRequests')->setStatus($id, $this->field('status'));

        return $ok ? $this->done('/admin/requests', lang('Admin.update.saved')) : $this->failed('/admin/requests', lang('Admin.requests.gone'));
    }
}
