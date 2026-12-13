<?php

declare(strict_types=1);

namespace App\Controllers;

/**
 * What PMS is built from, and the attribution TMDB requires (MET-03).
 */
class About extends BaseController
{
    /** The approved TMDB logo, unmodified, as downloaded from themoviedb.org. */
    private const TMDB_LOGO = 'assets/vendor/tmdb/tmdb-logo.svg';

    private const COMPONENTS = [
        ['CodeIgniter 4', 'MIT'],
        ['CodeIgniter Shield', 'MIT'],
        ['Bootstrap', 'MIT'],
        ['hls.js', 'Apache-2.0'],
        ['GuessIt', 'LGPL-3.0'],
        ['FFmpeg', 'LGPL-2.1+ / GPL'],
        ['SQLite', 'Public domain'],
    ];

    public function index(): string
    {
        $update = null;

        if (auth()->loggedIn() && auth()->user()->inGroup('admin')) {
            $update = \Modules\Admin\Controllers\UpdatePanel::data(auth()->user());
        }

        return view('about', [
            'update'     => $update,
            'title'      => lang('App.about.title'),
            'components' => self::COMPONENTS,
            'tmdbLogo'   => is_file(FCPATH . self::TMDB_LOGO) ? '/' . self::TMDB_LOGO : null,
        ]);
    }
}
