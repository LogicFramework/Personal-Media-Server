<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;

/**
 * The page of an actor, director or writer.
 */
class PersonController extends BrowseController
{
    public function show(string $id): string
    {
        $page = service('personPages')->of($this->actor(), $this->profile()->id, $this->id($id), service('language')->getLocale());

        if ($page === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Modules\Browse\Views\person', $page + [
            'title' => $page['person']['name'],
            'nav'   => 'search',
        ]);
    }
}
