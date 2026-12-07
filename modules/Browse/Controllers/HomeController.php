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
            'featured' => $home->featured($actor, $profile, $continue, $recent),
            'isAdmin'  => $actor->isAdmin,
            'continue' => $continue,
            'recent'   => $recent,
        ]);
    }
}
