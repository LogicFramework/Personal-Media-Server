<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Library\Services\LibraryException;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Jobs\FetchRequest;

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

        return view('Modules\Browse\Views\\' . ($isShow ? 'show' : 'movie'), $data + [
            'title'   => $title->name,
            'nav'     => $isShow ? 'shows' : 'movies',
            'correct' => $actor->isAdmin,
            'rescan'  => $this->mayScan($actor, $title),
            'refresh' => $actor->isAdmin && $this->hasMetadata(),
        ]);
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

        if (! $this->hasMetadata()) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (! service('catalogMetadata')->requestRefresh($top->id)) {
            return redirect()->to('/titles/' . $top->id)->with('error', lang('Browse.title.refreshNothing'));
        }

        FetchRequest::push();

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

    private function hasMetadata(): bool
    {
        /** @var Metadata $config */
        $config = config(Metadata::class);

        return $config->token() !== '';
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
