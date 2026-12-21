<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers;

/**
 * The home page.
 */
class HomeController extends BrowseController
{
    public function index(): string
    {
        $actor    = $this->actor();
        $profile  = $this->profile()->id;
        $home     = service('homeContent');
        $continue = $home->continueRow($actor, $profile);
        $recent   = $home->recentRow($actor, $profile);

        return view('Modules\Browse\Views\home', [
            'title'    => lang('App.home.title'),
            'nav'      => 'home',
            'slides'   => $home->slides($actor, $profile, $continue, $recent),
            'continue' => $continue,
            'recent'   => $recent,
            'unwatchedEpisodes' => $home->unwatchedEpisodes($actor, $profile, $continue),
            'unwatchedMovies'   => $home->unwatchedMovies($actor, $profile),
            'genres'   => $home->genreRows($actor, $profile),
            'missing'  => $home->missingRow($actor, $profile),
            'discover' => $home->discoverRow($actor, $profile),
        ]);
    }
}
