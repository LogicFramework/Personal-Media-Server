<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Admin\Config\Services;

/**
 * Integrations (docs/UI-UX.md): the key Sonarr, Radarr or a script asks for a scan with (ADM-08),
 * and where news is sent, ntfy or webhooks (ADM-09). Changes ask for the password again; a test
 * message does not, and like every message it is sent by the worker, not here.
 */
class IntegrationController extends AdminController
{
    private const ADDRESS = '/admin/integrations';

    public function index(): string
    {
        return $this->integrations();
    }

    /** The new key is part of this answer only: it is not stored, flashed or shown again. */
    public function createKey(): RedirectResponse|string
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        $key = Services::integrationKey()->create($this->actorId(), $this->address());
        $this->response->setHeader('Cache-Control', 'no-store');

        return $this->integrations(['newKey' => $key, 'message' => lang('Admin.integrations.key.created')]);
    }

    public function revokeKey(): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        Services::integrationKey()->revoke($this->actorId(), $this->address());

        return $this->done(self::ADDRESS, lang('Admin.integrations.key.revoked'));
    }

    public function addTarget(): RedirectResponse
    {
        $events = $this->request->getPost('events');
        $input  = [
            'kind'   => $this->field('kind'),
            'url'    => mb_substr($this->field('url'), 0, 600),
            'topic'  => mb_substr($this->field('topic'), 0, 100),
            'token'  => mb_substr($this->field('token'), 0, 300),
            'secret' => mb_substr($this->field('secret'), 0, 300),
            'events' => is_array($events) ? array_values(array_filter($events, 'is_string')) : [],
        ];

        $errors = ($refusal = $this->unconfirmed()) !== null
            ? [$refusal]
            : Services::notificationTargets()->add($this->actorId(), $input, $this->address());

        if ($errors !== []) {
            // Topics, tokens and secrets are sealed once stored, and not put back into the form either.
            return $this->failed(self::ADDRESS, implode(' ', $errors))->with('old_target', ['kind' => $input['kind'], 'url' => $input['url'], 'events' => $input['events']]);
        }

        Services::announcements()->startCursor();

        return $this->done(self::ADDRESS, lang('Admin.integrations.targets.added'));
    }

    public function testTarget(int $id): RedirectResponse
    {
        return Services::announcements()->test($id)
            ? $this->done(self::ADDRESS, lang('Admin.integrations.targets.testQueued'))
            : $this->failed(self::ADDRESS, lang('Admin.integrations.targets.unknown'));
    }

    public function removeTarget(int $id): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        return Services::notificationTargets()->remove($this->actorId(), $id, $this->address())
            ? $this->done(self::ADDRESS, lang('Admin.integrations.targets.removed'))
            : $this->failed(self::ADDRESS, lang('Admin.integrations.targets.unknown'));
    }

    /** @param array<string, mixed> $data */
    private function integrations(array $data = []): string
    {
        return $this->page('integrations', 'integrations', lang('Admin.integrations.title'), $data + [
            'newKey'       => null,
            'message'      => null,
            'keyCreatedAt' => Services::integrationKey()->createdAt(),
            'scanUrl'      => rtrim(config('App')->baseURL, '/') . '/api/v1/integrations/scan',
            'targets'      => Services::notificationTargets()->all(),
            'old'          => is_array(session('old_target')) ? session('old_target') : [],
        ]);
    }
}
