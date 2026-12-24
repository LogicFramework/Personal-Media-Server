<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

/**
 * What the selected profile watched, newest first.
 */
class HistoryController extends BrowseController
{
    private const HISTORY = 50;

    public function index(): string
    {
        $page  = max(1, min(1_000_000, (int) $this->query('page')));
        $found = service('watchHistory')->history($this->actor(), $this->profile()->id, $page, self::HISTORY);

        return view('Modules\Browse\Views\history', [
            'title'   => lang('Browse.history.title'),
            'history' => $found['data'],
            'page'    => $page,
            'pages'   => max(1, (int) ceil($found['total'] / self::HISTORY)),
        ]);
    }
}
