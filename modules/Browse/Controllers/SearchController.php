<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use Modules\Browse\Services\ListFilters;
use Modules\Browse\Services\SearchResults;

/**
 * Search by title, original title and actor.
 */
class SearchController extends BrowseController
{
    public function index(): string
    {
        $text  = ListFilters::fromQuery($this->filters())->text;
        $short = mb_strlen($text) < SearchResults::MIN_TEXT;

        return view('Modules\Browse\Views\search', [
            'title' => lang('App.nav.search'),
            'nav'   => 'search',
            'text'  => $text,
            'found' => $short ? null : service('searchResults')->find($this->actor(), $this->profile()->id, $text),
        ]);
    }
}
