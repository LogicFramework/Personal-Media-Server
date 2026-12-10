<?php

declare(strict_types=1);

namespace Modules\Identity\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\RedirectResponse;

/**
 * The device list on the account page. Removing a device only takes access
 * away, so it asks for no password, as the API does not.
 */
class DeviceListController extends BaseController
{
    public function delete(int $id): RedirectResponse
    {
        if (! service('devices')->revoke((int) auth()->user()->id, $id, $this->request->getIPAddress())) {
            return redirect()->to('/account')->with('error', lang('Identity.error.deviceNotFound'));
        }

        return redirect()->to('/account')->with('message', lang('Identity.devices.removed'));
    }
}
