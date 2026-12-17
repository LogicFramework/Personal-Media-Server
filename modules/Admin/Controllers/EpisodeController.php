<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

/**
 * Episodes that have aired and have no file yet (ADM-06): what to look for. Read-only; nothing is
 * downloaded and nothing is written to a media folder.
 */
class EpisodeController extends AdminController
{
    public function index(): string
    {
        return $this->page('episodes', 'episodes', lang('Admin.episodes.title'), ['shows' => service('expectedEpisodes')->report()]);
    }
}
