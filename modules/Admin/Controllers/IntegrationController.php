<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Admin\Config\Services;

/**
 * Integrations (docs/UI-UX.md): the key Sonarr, Radarr or a script asks for a scan with (ADM-08).
 * Making, replacing and revoking the key ask for the password again.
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

    /** @param array<string, mixed> $data */
    private function integrations(array $data = []): string
    {
        return $this->page('integrations', 'integrations', lang('Admin.integrations.title'), $data + [
            'newKey'       => null,
            'message'      => null,
            'keyCreatedAt' => Services::integrationKey()->createdAt(),
            'scanUrl'      => rtrim(config('App')->baseURL, '/') . '/api/v1/integrations/scan',
        ]);
    }
}
