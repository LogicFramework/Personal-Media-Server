<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\Exceptions\PageNotFoundException;
use Modules\Admin\Config\Services;
use Modules\Playback\Config\Services as PlaybackServices;

/**
 * Why a file does or does not stream: what the server knows about it, what it would do for a Cast
 * device, and a trial run of the stream preparation that the worker makes on request.
 */
class PlaybackCheckController extends AdminController
{
    public function show(int $fileId): string
    {
        $diagnosis = PlaybackServices::playbackDiagnosis()->describe($this->account(), $fileId) ?? throw PageNotFoundException::forPageNotFound();
        $checks    = Services::playbackChecks();

        return $this->page('playback_check', 'health', lang('Admin.playbackCheck.title'), [
            'diagnosis' => $diagnosis,
            'last'      => $checks->latest($fileId),
            'requested' => $checks->isRequested($fileId),
            'worker'    => Services::healthReports()->isWorkerConnected(),
        ]);
    }

    public function run(int $fileId): RedirectResponse
    {
        PlaybackServices::playbackDiagnosis()->describe($this->account(), $fileId) ?? throw PageNotFoundException::forPageNotFound();

        $queued = Services::playbackChecks()->requestBy($fileId, $this->actorId(), $this->address());

        return $this->done('/admin/playback-check/' . $fileId, lang($queued ? 'Admin.playbackCheck.queued' : 'Admin.playbackCheck.already'));
    }
}
