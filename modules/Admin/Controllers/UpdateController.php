<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;

/**
 * Whether a newer version exists on GitHub, and the one-button update. The update itself is done by
 * the host's script (deploy/update/pms-update.sh); nothing here starts a program.
 */
class UpdateController extends AdminController
{
    public function index(): string
    {
        return $this->page('update', 'update', lang('Admin.update.title'), UpdatePanel::data($this->account()));
    }

    public function check(): RedirectResponse
    {
        $to = $this->back();

        if (! service('updateChecker')->isEnabled() && $this->field('manual') !== '1') {
            return $this->failed($to, lang('Admin.update.off'));
        }

        $result = service('updateChecker')->check();

        if ($result === null) {
            return $this->failed($to, lang('Admin.update.unreachable'));
        }

        return $this->done($to, lang('Admin.update.checked_'));
    }

    public function automatic(): RedirectResponse
    {
        service('updateChecker')->setEnabled($this->field('enabled') === '1');

        return $this->done('/admin/update', lang('Admin.update.saved'));
    }

    public function run(): RedirectResponse
    {
        $to = $this->back();

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($to, $refusal);
        }

        $queued = service('updateBridge')->request($this->actorId(), $this->address());

        return $queued ? $this->done($to, lang('Admin.update.requested')) : $this->failed($to, lang('Admin.update.cannot'));
    }

    private function back(): string
    {
        return $this->field('back') === 'about' ? '/about' : '/admin/update';
    }
}
