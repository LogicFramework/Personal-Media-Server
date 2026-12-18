<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use Modules\Browse\Controllers\StatisticsController as PersonStatistics;
use Modules\Library\Services\Actor;

/**
 * What everyone on the server watched, with the time of each person.
 */
class StatisticsController extends AdminController
{
    public function index(): string
    {
        $year  = PersonStatistics::year((string) ($this->request->getGet('year') ?? ''));
        $actor = new Actor((int) $this->account()->id, true);

        return $this->page('statistics', 'statistics', lang('Admin.statistics.title'), [
            'stats' => service('viewingStatistics')->of($actor, null, $year),
        ]);
    }
}
