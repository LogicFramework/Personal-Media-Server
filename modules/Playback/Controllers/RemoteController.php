<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers;

use App\Controllers\BaseController;

/**
 * /remote: the phone page that controls a player of the same account.
 */
class RemoteController extends BaseController
{
    public function index(): string
    {
        $keys    = ['lost', 'play', 'pause', 'skipIntro', 'skipCredits', 'subtitlesOff', 'failed'];
        $strings = [];

        foreach ($keys as $key) {
            $strings[$key] = lang('Playback.remote.' . $key);
        }

        return view('Modules\Playback\Views\remote', [
            'title'   => lang('Playback.remote.title'),
            'nav'     => 'remote',
            'strings' => json_encode($strings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
