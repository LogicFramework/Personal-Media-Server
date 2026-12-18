<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Identity\Services\IdentityException;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;

/**
 * The page of a movie or show. A season or episode leads to its place on the
 * page of its show.
 */
class TitleController extends BrowseController
{
    public function show(string $id): RedirectResponse|string
    {
        $actor   = $this->actor();
        $catalog = service('catalog');
        $title   = $catalog->find($actor, $this->id($id));
        $top     = $title === null ? null : $catalog->top($title);

        if ($title === null || $top === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        if ($top->id !== $title->id) {
            return redirect()->to(self::address($top, $title));
        }

        $pages  = service('titlePages');
        $isShow = $title->kind === TitleKind::Show;
        $season = $this->query('season');
        $data   = $isShow
            ? $pages->show($actor, $this->profile()->id, $title, preg_match('/^\d{1,6}$/D', $season) === 1 ? (int) $season : null)
            : $pages->movie($actor, $this->profile()->id, $title);

        // No file at all: such a title is not listed, so it has no page either.
        if ($data === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        $profile = $this->profile();

        return view('Modules\Browse\Views\\' . ($isShow ? 'show' : 'movie'), $data + [
            'episodeView'  => $profile->episodeView,
            'episodeOrder' => $profile->episodeOrder,
            'title'   => $title->name,
            'nav'     => $isShow ? 'shows' : 'movies',
            'correct' => $actor->isAdmin,
            'rescan'  => $this->mayScan($actor, $title),
            'refresh' => $actor->isAdmin && service('titleReview')->canRefresh(),
        ]);
    }

    /**
     * Keeps how the person likes the episodes of a show (a list or a grid, newest or oldest
     * first) and goes back to the season they were on. Every show uses it afterwards.
     */
    public function episodeLayout(string $id): RedirectResponse
    {
        $input = [];

        foreach (['view' => 'episode_view', 'order' => 'episode_order'] as $field => $column) {
            $value = $this->request->getPost($field);

            if (is_string($value) && $value !== '') {
                $input[$column] = $value;
            }
        }

        $season = $this->request->getPost('season');
        $back   = '/titles/' . $this->id($id) . (is_string($season) && preg_match('/^\d{1,6}$/D', $season) === 1 ? '?season=' . $season : '') . '#episodes';

        try {
            service('profiles')->update(auth()->user(), $input);
        } catch (IdentityException) {
            // Only a forged form sends anything else; the page stays as it was.
        }

        return redirect()->to($back);
    }

    /** Queues a scan of the library of a title, for whoever manages the library. */
    public function rescan(string $id): ResponseInterface
    {
        $actor = $this->actor();
        $top   = $this->topOf($actor, $id);
        $back  = redirect()->to('/titles/' . $top->id);

        try {
            $queued = service('libraryAccess')->scan($actor, (int) $top->libraryId);
        } catch (LibraryException $e) {
            if ($e->errorCode === 'forbidden') {
                return $this->response
                    ->setStatusCode(403)
                    ->setBody(view('Modules\Identity\Views\forbidden', ['title' => lang('Identity.forbidden.title'), 'message' => $e->getMessage()]));
            }

            return $back->with('error', $e->getMessage());
        }

        return $back->with('message', lang($queued ? 'Browse.title.scanQueued' : 'Browse.title.scanAlready'));
    }

    /** Queues a new lookup of what is known about a title. The route requires an administrator. */
    public function refresh(string $id): RedirectResponse
    {
        $top = $this->topOf($this->actor(), $id);

        $review = service('titleReview');

        if (! $review->canRefresh()) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (! $review->refresh($top)) {
            return redirect()->to('/titles/' . $top->id)->with('error', lang('Browse.title.refreshNothing'));
        }

        return redirect()->to('/titles/' . $top->id)->with('message', lang('Browse.title.refreshQueued'));
    }

    /** The movie or show of a title the account may see. */
    private function topOf(Actor $actor, string $id): Title
    {
        $catalog = service('catalog');
        $title   = $catalog->find($actor, $this->id($id));

        return ($title === null ? null : $catalog->top($title)) ?? throw PageNotFoundException::forPageNotFound();
    }

    private function mayScan(Actor $actor, Title $title): bool
    {
        $access = service('libraryAccess');

        foreach ($access->visible($actor) as $library) {
            if ($library->id === $title->libraryId) {
                return $library->enabled && $access->canManage($actor, $library);
            }
        }

        return false;
    }

    /** Where a title is found on the page of its movie or show. */
    public static function address(Title $top, Title $title): string
    {
        return '/titles/' . $top->id . match ($title->kind) {
            TitleKind::Season  => '?season=' . $title->seasonNumber . '#episodes',
            TitleKind::Episode => '?season=' . $title->seasonNumber . '#episode-' . $title->id,
            default            => '',
        };
    }
}
