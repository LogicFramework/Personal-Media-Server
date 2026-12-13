<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

/** Who watched what and when, and the figures of the last month. */
class ViewingController extends AdminController
{
    public function index(): string
    {
        $user   = (int) $this->request->getGet('user');
        $page   = max(1, min(1_000_000, (int) $this->request->getGet('page')));
        $report = service('viewingReport');
        $found  = $report->history($user > 0 ? $user : null, $page);

        return $this->page('viewing', 'viewing', lang('Admin.viewing.title'), [
            'summary' => $report->summary(30),
            'rows'    => $found['rows'],
            'user'    => $user > 0 ? $user : null,
            'page'    => $page,
            'pages'   => max(1, (int) ceil($found['total'] / \Modules\Admin\Services\ViewingReport::PER_PAGE)),
        ]);
    }
}
