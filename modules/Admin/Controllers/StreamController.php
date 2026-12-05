<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Playback\Config\Services;

/**
 * Active playback sessions and stopping them (ADM-04).
 */
class StreamController extends AdminController
{
    public function index(): string
    {
        return $this->page('streams', 'streams', lang('Admin.streams.title'), [
            'sessions' => Services::streamMonitor()->active(),
        ]);
    }

    public function stop(string $id): RedirectResponse
    {
        return Services::streamMonitor()->stop($this->actorId(), $id, $this->address())
            ? $this->done('/admin/streams', lang('Admin.streams.stopped'))
            : $this->failed('/admin/streams', lang('Admin.streams.gone'));
    }
}
