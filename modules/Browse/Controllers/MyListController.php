<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\I18n\Time;
use Modules\Activity\Services\ProfileList;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\TitleKind;

/**
 * Watchlist, favorites and history of the selected profile.
 */
class MyListController extends BrowseController
{
    private const TABS = ['watchlist', 'favorites', 'history'];

    private const HISTORY = 50;

    public function index(): string
    {
        $actor   = $this->actor();
        $profile = $this->profile()->id;
        $tab     = in_array($this->query('tab'), self::TABS, true) ? $this->query('tab') : self::TABS[0];
        $page    = max(1, min(1_000_000, (int) $this->query('page')));
        $cards   = $history = [];

        if ($tab === 'history') {
            $found = service('viewing')->history($actor, $profile, $page, self::HISTORY);
            $pages = max(1, (int) ceil($found['total'] / self::HISTORY));

            foreach ($found['data'] as $row) {
                $history[] = $row + ['at' => Time::parse($row['ended_at'])->setTimezone(app_timezone())];
            }
        } else {
            $added   = service('profileLists')->addedAt($profile, ProfileList::from($tab));
            $listing = service('catalogBrowser')->page($actor, new BrowseQuery(
                [TitleKind::Movie, TitleKind::Show],
                onlyIds: array_keys($added),
                sort: BrowseSort::Ranked,
                ranks: $added,
            ), $page);
            $page  = $listing->page;
            $pages = $listing->pages;
            $cards = service('titleCards')->of($actor, $profile, $listing->titles);
        }

        return view('Modules\Browse\Views\mylist', [
            'title'   => lang('App.nav.mylist'),
            'nav'     => 'mylist',
            'tab'     => $tab,
            'tabs'    => self::TABS,
            'cards'   => $cards,
            'history' => $history,
            'page'    => $page,
            'pages'   => $pages,
        ]);
    }
}
