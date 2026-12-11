<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers\Api;

use App\Support\Problem;
use CodeIgniter\HTTP\ResponseInterface;
use Modules\Library\Controllers\Api\ManagementController;
use Modules\Playback\Config\Services;

/**
 * Active playback sessions and stopping them (ADM-04).
 */
class StreamController extends ManagementController
{
    public function index(): ResponseInterface
    {
        $data = array_map(fn (array $session): array => [
            'id'         => $session['id'],
            'username'   => $session['username'],
            'profile'    => $session['profile'],
            'file'       => $session['file'],
            'target'     => $session['target'],
            'mode'       => $session['mode'],
            'status'     => $session['status'],
            'started_at' => $this->iso($session['startedAt']),
            'seen_at'    => $this->iso($session['seenAt']),
            'in_use'     => $session['inUse'],
        ], Services::streamMonitor()->active());

        return $this->paged($data, 1, count($data), count($data));
    }

    public function stop(string $id): ResponseInterface
    {
        return Services::streamMonitor()->stop((int) $this->account()->id, $id, $this->request->getIPAddress())
            ? $this->noContent()
            : Problem::response(404, 'not_found', lang('Admin.streams.gone'));
    }
}
