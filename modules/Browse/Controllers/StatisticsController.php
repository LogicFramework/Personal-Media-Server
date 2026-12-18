<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

/**
 * /statistics: what the signed-in person watched.
 */
class StatisticsController extends BrowseController
{
    public function index(): string
    {
        return view('Modules\Browse\Views\statistics', [
            'title' => lang('Browse.stats.title'),
            'nav'   => 'statistics',
            'stats' => service('viewingStatistics')->of($this->actor(), $this->profile()->id, self::year($this->query('year'))),
        ]);
    }

    /** A year from the address, or this one. */
    public static function year(string $value): int
    {
        $now = (int) gmdate('Y');

        return preg_match('/^\d{4}$/D', $value) === 1 && (int) $value >= 2000 && (int) $value <= $now ? (int) $value : $now;
    }
}
