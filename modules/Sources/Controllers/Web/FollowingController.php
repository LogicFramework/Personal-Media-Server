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

    /**
     * The player of the source, shown in a frame with the rights of a stranger: it may run its
     * own scripts but not open windows, navigate this page or reach its data. Only the host
     * of the episode's page is allowed to be framed, and only here.
     */
    public function watch(string $id, string $season, string $episode): string
    {
        $seriesId = $this->id($id);
        $tracking = new \Modules\Sources\Tracking\TrackingRepository(\Config\Database::connect());
        $series   = $tracking->followOf($this->profile()->id, $seriesId) === null ? null : $tracking->find($seriesId);
        $url      = $series === null ? null : $tracking->pageUrl($seriesId, $this->id($season), $this->id($episode));
        $parts    = $url === null ? false : parse_url($url);

        if ($series === null || $parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            throw PageNotFoundException::forPageNotFound();
        }

        service('csp')->addFrameSrc('https://' . $parts['host']);

        $item = $tracking->pageItem($seriesId, $this->id($season), $this->id($episode));

        return view('Modules\Sources\Views\following\watch', [
            'title'    => (string) $series['name'],
            'seriesId' => $seriesId,
            'name'     => (string) $series['name'],
            'code'     => sprintf('S%02dE%02d', $this->id($season), $this->id($episode)),
            'season'   => $this->id($season),
            'episode'  => $this->id($episode),
            'url'      => $url,
            'canGet'   => $this->mayDownload() && $item !== null,
            'task'     => $item === null ? null : (new \Modules\Sources\Downloads\DownloadRepository(\Config\Database::connect()))->ofItem($item['id']),
        ]);
    }

    /**
     * The file address of an episode, pasted by an administrator who found it in their own
     * browser. The server downloads it into the import root with the usual checks (real video
     * only, size, quota, free space, never over an existing file). The host of the address is
     * the only one allowed for this source.
     */
    public function download(string $id, string $season, string $episode): RedirectResponse
    {
        $seriesId = $this->id($id);
        $back     = "/following/{$seriesId}/watch/" . $this->id($season) . '/' . $this->id($episode);
        $tracking = new \Modules\Sources\Tracking\TrackingRepository(\Config\Database::connect());
        $item     = $tracking->followOf($this->profile()->id, $seriesId) === null ? null : $tracking->pageItem($seriesId, $this->id($season), $this->id($episode));

        if ($item === null || ! $this->mayDownload()) {
            throw PageNotFoundException::forPageNotFound();
        }

        $url   = $this->post('url');
        $parts = parse_url($url);
        $host  = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        try {
            if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user'])) {
                throw new InvalidArgumentException('address');
            }

            $sources = new \Modules\Sources\Repositories\SourceRepository(\Config\Database::connect());
            $hosts   = \Modules\Sources\Repositories\SourceRepository::hosts([...($sources->downloadTerms($item['source_id'])['hosts'] ?? []), $host]);
            $sources->authorizeDownload($item['source_id'], $this->me()->id, 'own_server', $hosts);
        } catch (InvalidArgumentException) {
            return redirect()->to($back)->with('error', lang('Sources.following.badLink'));
        }

        $task = (new \Modules\Sources\Downloads\DownloadRepository(\Config\Database::connect()))->requestLink($item['source_id'], $item['id'], mb_substr($url, 0, 2000), (int) $this->me()->id);

        if ($task === null) {
            return redirect()->to($back)->with('error', lang('Sources.following.alreadyDownloaded'));
        }

        service('jobQueue')->push(\Modules\Sources\Jobs\DownloadFileJob::TYPE, ['task_id' => $task], ScanSourceJob::QUEUE, 0, 1, 0, \Modules\Sources\Jobs\DownloadFileJob::TYPE . ':' . $task);
        service('auditLog')->record('sources.download_link', (int) $this->me()->id, context: ['source' => $item['source_id'], 'host' => $host]);

        return redirect()->to($back)->with('message', lang('Sources.following.downloadQueued'));
    }

    /** The signed-in account; the global filter guarantees one. */
    private function me(): \CodeIgniter\Shield\Entities\User
    {
        /** @var \CodeIgniter\Shield\Entities\User $account */
        $account = auth()->user();

        return $account;
    }

    /** Only an administrator writes into the import root, and only while the operator allows downloads. */
    private function mayDownload(): bool
    {
        return config(\Modules\Sources\Config\Sources::class)->downloadsEnabled
            && $this->me()->inGroup(\Modules\Identity\Services\AccountService::ROLE_ADMIN);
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
