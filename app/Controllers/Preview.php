<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Support\Preview\SampleCatalog;
use App\Support\Preview\SampleTitle;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Pms;

/**
 * The interface components with invented data, until the real screens exist.
 */
class Preview extends BaseController
{
    public function home(): string
    {
        $catalog = $this->catalog();

        return view('preview/home', [
            'title'    => lang('App.nav.home'),
            'nav'      => 'home',
            'preview'  => true,
            'featured' => $catalog->featured(),
            'continue' => $catalog->inProgress(),
            'recent'   => array_slice($catalog->all(), 0, SampleCatalog::ROW_LIMIT),
        ]);
    }

    public function movies(): RedirectResponse|string
    {
        $catalog = $this->catalog();
        $genre   = $this->query('genre');
        $sort    = $this->query('sort');
        $filters = [
            'q'         => mb_substr(trim($this->query('q')), 0, 100),
            'unwatched' => $this->query('unwatched') === '1',
            'genre'     => in_array($genre, SampleCatalog::GENRES, true) ? $genre : '',
            'sort'      => in_array($sort, SampleCatalog::SORTS, true) ? $sort : 'added',
        ];
        $found = $catalog->search($filters['q'], $filters['unwatched'], $filters['genre'], $filters['sort']);

        // "Surprise me": a random unwatched title among those matching the filters.
        if ($this->query('surprise') === '1') {
            $candidates = array_values(array_filter($found, static fn (SampleTitle $t): bool => ! $t->watched));

            if ($candidates !== []) {
                return redirect()->to('/preview/titles/' . $candidates[array_rand($candidates)]->slug);
            }
        }

        return view('preview/movies', [
            'title'   => lang('App.nav.movies'),
            'nav'     => 'movies',
            'preview' => true,
            'recent'  => array_slice($catalog->all(), 0, SampleCatalog::ROW_LIMIT),
            'found'   => $found,
            'filters' => $filters,
        ]);
    }

    public function title(string $slug): string
    {
        $catalog = $this->catalog();
        $item    = $catalog->find($slug) ?? throw PageNotFoundException::forPageNotFound();

        return view('preview/title', [
            'title'   => $item->name,
            'nav'     => 'movies',
            'preview' => true,
            'item'    => $item,
            'cast'    => $catalog->cast(),
        ]);
    }

    private function catalog(): SampleCatalog
    {
        if (! config(Pms::class)->uiPreview) {
            throw PageNotFoundException::forPageNotFound();
        }

        return new SampleCatalog();
    }

    private function query(string $name): string
    {
        $value = $this->request->getGet($name);

        return is_string($value) ? $value : '';
    }
}
