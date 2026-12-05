<?php

declare(strict_types=1);

namespace Modules\Catalog\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Shield\Entities\User;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Identity\Services\AccountService;
use Modules\Library\Services\Actor;

/**
 * The lists of movies and shows and the page of one title.
 */
class CatalogController extends BaseController
{
    public function movies(): string
    {
        return $this->listing(TitleKind::Movie, 'movies', 'movie');
    }

    public function shows(): string
    {
        return $this->listing(TitleKind::Show, 'shows', 'tv');
    }

    public function title(string $id): RedirectResponse|string
    {
        $actor   = $this->actor();
        $catalog = service('catalog');
        // Longer numbers than any id would overflow, in PHP and in PostgreSQL.
        $title = strlen($id) <= 18 ? $catalog->find($actor, (int) $id) : null;
        $top   = $title === null ? null : $catalog->top($title);

        if ($top === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        // Seasons and episodes are shown on the page of their show.
        if ($top->id !== $title->id) {
            return redirect()->to('/titles/' . $top->id . '#season-' . $title->seasonNumber);
        }

        $isMovie = $title->kind === TitleKind::Movie;
        $files   = $isMovie ? $catalog->filesOf($title) : [];
        $seasons = $isMovie ? [] : $catalog->seasonsOf($title);

        // Nothing to play: such a title is not listed, so it has no page either.
        if ($files === [] && $seasons === []) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Modules\Catalog\Views\title', [
            'title'   => $title->name,
            'nav'     => $isMovie ? 'movies' : 'shows',
            'item'    => $title,
            'files'   => $files,
            'seasons' => $seasons,
            'correct' => $actor->isAdmin,
            'poster'  => service('titleArtwork')->urls([$title->id], Artwork::POSTER)[$title->id] ?? null,
        ]);
    }

    private function listing(TitleKind $kind, string $nav, string $symbol): string
    {
        $page    = $this->request->getGet('page');
        $listing = service('catalog')->list($this->actor(), $kind, is_string($page) ? (int) $page : 1);

        return view('Modules\Catalog\Views\list', [
            'title'   => lang('App.nav.' . $nav),
            'heading' => lang('App.nav.' . $nav),
            'nav'     => $nav,
            'symbol'  => $symbol,
            'listing' => $listing,
            'posters' => service('titleArtwork')->urls(array_map(static fn (Title $t): int => $t->id, $listing->titles), Artwork::POSTER),
        ]);
    }

    private function actor(): Actor
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();

        return new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
    }
}
