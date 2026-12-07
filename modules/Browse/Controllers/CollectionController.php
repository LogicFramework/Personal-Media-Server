<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Browse\Services\ListFilters;

/**
 * The list of collections and the page of one (BRW-08).
 */
class CollectionController extends BrowseController
{
    public function index(): string
    {
        $filters = ListFilters::fromQuery($this->filters());
        $listing = service('catalogCollections')->page($this->actor(), $filters->text, $filters->page);

        return view('Modules\Browse\Views\collections', [
            'title'   => lang('App.nav.collections'),
            'nav'     => 'collections',
            'filters' => $filters,
            'listing' => $listing,
            'cards'   => service('collectionCards')->of($this->profile()->id, $listing->entries),
        ]);
    }

    public function show(string $id): string
    {
        $actor = $this->actor();
        $found = service('catalogCollections')->find($actor, $this->id($id));

        if ($found === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        $profile = $this->profile();
        $page    = service('collectionPages')->of($actor, $profile->id, $found);

        return view('Modules\Browse\Views\collection', $page + [
            'title' => $found->collection->name,
            'nav'   => 'collections',
        ]);
    }
}
