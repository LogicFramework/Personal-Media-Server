<?php

declare(strict_types=1);

namespace Modules\Sources\Controllers\Web;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use InvalidArgumentException;
use Modules\Browse\Controllers\BrowseController;

/**
 * The shows a profile follows and what is new, missing or next to watch (EXT-11, EXT-12).
 * Every request is about the selected profile only.
 */
class FollowingController extends BrowseController
{
    public function index(): string
    {
        return view('Modules\Sources\Views\following\index', [
            'title' => lang('Sources.following.title'),
            'views' => service('sourceTracking')->overview($this->profile()->id),
        ]);
    }

    public function follow(): RedirectResponse
    {
        $name = $this->post('name');

        try {
            service('sourceTracking')->follow($this->profile()->id, null, $name, $this->post('specials') === '1');
        } catch (InvalidArgumentException) {
            return redirect()->to('/following')->with('error', lang('Sources.following.badName'));
        }

        return redirect()->to('/following')->with('message', lang('Sources.following.followed'));
    }

    public function show(string $id): string
    {
        $view = service('sourceTracking')->view($this->profile()->id, $this->id($id));

        if ($view === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Modules\Sources\Views\following\show', ['title' => $view->name, 'view' => $view]);
    }

    public function unfollow(string $id): RedirectResponse
    {
        service('sourceTracking')->unfollow($this->profile()->id, $this->id($id));

        return redirect()->to('/following')->with('message', lang('Sources.following.unfollowed'));
    }

    public function specials(string $id): RedirectResponse
    {
        service('sourceTracking')->includeSpecials($this->profile()->id, $this->id($id), $this->post('specials') === '1');

        return redirect()->to('/following/' . $this->id($id))->with('message', lang('Sources.following.saved'));
    }

    private function post(string $name): string
    {
        $value = $this->request->getPost($name);

        return is_string($value) ? mb_substr(trim($value), 0, 200) : '';
    }
}
