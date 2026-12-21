<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Whether a newer version exists on GitHub, and the one-button update. The update itself is done by
 * the host's script (deploy/update/pms-update.sh); nothing here starts a program.
 */
class UpdateController extends AdminController
{
    /** Sent by update-panel.js: answer with the panel instead of going back to the page. */
    private const PANEL_HEADER = 'X-Update-Panel';

    public function index(): string
    {
        return $this->page('update', 'update', lang('Admin.update.title'), UpdatePanel::data($this->account()));
    }

    /**
     * Asks GitHub. A page's script (header X-Update-Panel: 1) gets the panel back, with the answer or
     * with the note that GitHub could not be reached; a form without script goes back to its page.
     * Not X-Requested-With: for such requests the framework resends the session cookie.
     */
    public function check(): RedirectResponse|ResponseInterface
    {
        $to = $this->back();

        if (! service('updateChecker')->isEnabled() && $this->field('manual') !== '1') {
            return $this->failed($to, lang('Admin.update.off'));
        }

        $result = service('updateChecker')->check();

        if ($this->request->getHeaderLine(self::PANEL_HEADER) === '1') {
            return $this->panel();
        }

        if ($result === null) {
            return $this->failed($to, lang('Admin.update.unreachable'));
        }

        return $this->done($to, lang('Admin.update.checked_'));
    }

    /**
     * GET admin/update/panel: the panel alone, for a page that follows an update while it runs.
     * Never asks GitHub.
     */
    public function panel(): ResponseInterface
    {
        $data = ['autoCheck' => false, 'back' => $this->back() === '/about' ? 'about' : 'admin'] + UpdatePanel::data($this->account());

        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'no-store')
            ->setBody(view('Modules\Admin\Views\update_panel', $data, ['saveData' => false]));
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
        $back = $this->request->getMethod() === 'GET' ? $this->request->getGet('back') : $this->field('back');

        return $back === 'about' ? '/about' : '/admin/update';
    }
}
