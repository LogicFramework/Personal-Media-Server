<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Browse\Services\HomeContent;
use Modules\Browse\Services\ListFilters;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\TitleKind;

/**
 * The lists of movies and of shows.
 */
class ListController extends BrowseController
{
    public function movies(): RedirectResponse|string
    {
        return $this->listing(TitleKind::Movie, 'movies', 'movie');
    }

    public function shows(): RedirectResponse|string
    {
        return $this->listing(TitleKind::Show, 'shows', 'tv');
    }

    private function listing(TitleKind $kind, string $nav, string $symbol): RedirectResponse|string
    {
        $actor   = $this->actor();
        $profile = $this->profile();
        $filters = ListFilters::fromQuery($this->filters());
        $list    = service('titleList');
        $none    = false;

        if ($this->query('surprise') === '1') {
            $found = $list->surprise($actor, $profile->id, $kind, $filters);

            if ($found !== null) {
                return redirect()->to('/titles/' . $found);
            }

            $none = true;
        }

        // Selection mode: the cards carry checkboxes, so it is always the grid.
        $select  = $this->query('select') === '1';
        $view    = $select ? 'grid' : ($filters->view ?? ($profile->viewMode === 'list' ? 'list' : 'grid'));
        $listing = $list->page($actor, $profile->id, $kind, $filters);
        $cards   = service('titleCards');
        $recent  = [];

        // The newest first, above the whole collection, while nothing is narrowed.
        if (! $select && $filters->isPlain() && $listing->page === 1 && $listing->pages > 1) {
            $recent = $cards->of($actor, $profile->id, service('catalogBrowser')->first(
                $actor,
                new BrowseQuery([$kind], enabledOnly: true, sort: BrowseSort::Added),
                HomeContent::ROW,
            ));
        }

        return view('Modules\Browse\Views\list', [
            'title'   => lang('App.nav.' . $nav),
            'nav'     => $nav,
            'symbol'  => $symbol,
            'filters' => $filters,
            'choices' => $list->choices($actor, $kind),
            'view'    => $view,
            'listing' => $listing,
            'cards'   => $cards->of($actor, $profile->id, $listing->titles, $view === 'list'),
            'recent'  => $recent,
            'none'    => $none,
            'select'  => $select,
        ]);
    }
}
