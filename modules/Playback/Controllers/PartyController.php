<?php

declare(strict_types=1);

namespace Modules\Playback\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Playback\Services\Sessions\PlaybackException;

/**
 * The invitation link of a watch party: joins the signed-in account and opens the player. An
 * account that may not play the file gets the same answer as for an unknown party.
 */
class PartyController extends BaseController
{
    public function join(string $code): RedirectResponse
    {
        $account = auth()->user();

        try {
            $file = service('watchParties')->join($account, service('activeProfile')->current($account), $code);
        } catch (PlaybackException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return redirect()->to('/play/' . $file . '?party=' . $code);
    }
}
