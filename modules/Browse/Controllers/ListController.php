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

        // Shows that other modules bring into this list (the first page of the plain list only).
        $extra = new \ArrayObject();

        if ($kind === TitleKind::Show && $filters->isPlain() && $filters->page === 1) {
            \CodeIgniter\Events\Events::trigger('browse.shows', $extra, $profile->id);
        }

        $view    = $filters->view ?? ($profile->viewMode === 'list' ? 'list' : 'grid');
        $listing = $list->page($actor, $profile->id, $kind, $filters);
        $cards   = service('titleCards');
        $recent  = [];

        // The newest first, above the whole collection, while nothing is narrowed.
        if ($filters->isPlain() && $listing->page === 1 && $listing->pages > 1) {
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
            'extra'   => $extra->getArrayCopy(),
        ]);
    }
}
