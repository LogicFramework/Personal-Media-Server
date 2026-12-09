<?php

declare(strict_types=1);

namespace Modules\Sources\Controllers\Web;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use InvalidArgumentException;
use Modules\Browse\Controllers\BrowseController;
use Modules\Sources\Jobs\LookupShowsJob;
use Modules\Sources\Jobs\ScanSourceJob;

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
            return redirect()->to($this->back())->with('error', lang('Sources.following.badName'));
        }

        service('jobQueue')->push(LookupShowsJob::TYPE, [], ScanSourceJob::QUEUE, 0, 1, 0, LookupShowsJob::TYPE);

        return redirect()->to($this->back())->with('message', lang('Sources.following.followed'));
    }

    public function show(string $id): string
    {
        $view = service('sourceTracking')->view($this->profile()->id, $this->id($id));

        if ($view === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Modules\Sources\Views\following\show', ['title' => $view->name, 'view' => $view]);
    }

    /** The picture of a followed show; only a profile that follows it may see it. */
    public function poster(string $id): \CodeIgniter\HTTP\ResponseInterface
    {
        $series = (new \Modules\Sources\Tracking\TrackingRepository(\Config\Database::connect()));
        $row    = $series->find($this->id($id));
        $cache  = config(\Config\Pms::class)->cachePath;
        $store  = $cache === '' ? null : new \Modules\Sources\Artwork\PosterStore($cache);
        $name   = $row === null ? null : (string) ($row['poster_name'] ?? '');

        if ($store === null || $name === null || $name === '' || $series->followOf($this->profile()->id, (int) $row['id']) === null || ! $store->exists($name)) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('Content-Type', $store->type($name))
            ->setHeader('X-Accel-Redirect', $store->accelUri($name));
    }

    public function unfollow(string $id): RedirectResponse
    {
        service('sourceTracking')->unfollow($this->profile()->id, $this->id($id));

        return redirect()->to($this->back())->with('message', lang('Sources.following.unfollowed'));
    }

    public function specials(string $id): RedirectResponse
    {
        service('sourceTracking')->includeSpecials($this->profile()->id, $this->id($id), $this->post('specials') === '1');

        return redirect()->to('/following/' . $this->id($id))->with('message', lang('Sources.following.saved'));
    }

    /** Where to go after: a page of this server named by the form, else the list. */
    private function back(): string
    {
        $to = $this->post('return');

        return preg_match('#^/[A-Za-z0-9/_-]*$#', $to) === 1 ? $to : '/following';
    }

    private function post(string $name): string
    {
        $value = $this->request->getPost($name);

        return is_string($value) ? mb_substr(trim($value), 0, 200) : '';
    }
}
