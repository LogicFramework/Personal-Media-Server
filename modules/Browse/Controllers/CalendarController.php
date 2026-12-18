<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\I18n\Time;
use DateTimeImmutable;

/**
 * The episodes that air in the coming days, of the profile's shows or of all of them.
 */
class CalendarController extends BrowseController
{
    public function index(): string
    {
        $all   = $this->query('all') === '1';
        $today = new DateTimeImmutable(Time::now(app_timezone())->format('Y-m-d'));

        return view('Modules\Browse\Views\calendar', [
            'title' => lang('Browse.calendar.title'),
            'nav'   => 'calendar',
            'all'   => $all,
            'today' => $today->format('Y-m-d'),
            'days'  => service('calendar')->days($this->actor(), $this->profile()->id, $all, $today),
        ]);
    }
}
