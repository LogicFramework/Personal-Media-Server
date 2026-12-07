<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;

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
        ]);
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
