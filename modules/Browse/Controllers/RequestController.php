<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use InvalidArgumentException;
use Modules\Identity\Controllers\ReadsInput;

/** A member asks for a title to be added and sees the answers. */
class RequestController extends BrowseController
{
    use ReadsInput;

    public function index(): string
    {
        return view('Modules\Browse\Views\requests', [
            'title'    => lang('Browse.requests.title'),
            'requests' => service('titleRequests')->of((int) auth()->user()->id),
        ]);
    }

    public function create(): RedirectResponse
    {
        try {
            service('titleRequests')->add((int) auth()->user()->id, $this->field('text'));
        } catch (InvalidArgumentException $e) {
            return redirect()->to('/requests')->with('error', lang($e->getMessage()));
        }

        return redirect()->to('/requests')->with('message', lang('Browse.requests.sent'));
    }
}
