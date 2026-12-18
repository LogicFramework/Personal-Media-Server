<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

/** Duplicates, unreadable files, files that do not decode cleanly and missing episodes. Read-only. */
class ReportController extends AdminController
{
    public function index(): string
    {
        $report = service('libraryReport');

        return $this->page('report', 'report', lang('Admin.report.title'), [
            'duplicates' => $report->duplicates(),
            'unreadable' => $report->unreadable(),
            'missing'    => $report->missingEpisodes(),
            'checks'     => service('fileChecks')->counts(),
            'damaged'    => service('fileChecks')->problems(),
        ]);
    }
}
