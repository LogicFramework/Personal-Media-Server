<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Modules\Admin\Config\Services;
use Modules\Metadata\Config\Metadata;
use Modules\Metadata\Services\TmdbTokenStore;

/**
 * The checklist after the first administrator is created: media folders, a library,
 * the worker, optional TMDB, and the health check. The TMDB token is entered here.
 */
class SetupController extends AdminController
{
    private const ADDRESS = '/admin/setup';

    public function index(): string
    {
        return $this->page('setup', 'setup', lang('Admin.setup.title'), [
            'state'      => Services::setupChecklist()->state(),
            'tokenInEnv' => config(Metadata::class)->tmdbToken !== '',
            'tokenSaved' => TmdbTokenStore::read() !== '',
        ]);
    }

    public function saveTmdb(): RedirectResponse
    {
        $token = trim(mb_substr($this->field('tmdb_token'), 0, 1001));
        $error = $this->unconfirmed() ?? Services::tmdbSetup()->save($this->actorId(), $token, $this->address());

        if ($error !== null) {
            // The token is never put back into the page.
            return $this->failed(self::ADDRESS, $error);
        }

        return $this->done(self::ADDRESS, lang('Admin.setup.tmdb.saved'));
    }

    public function removeTmdb(): RedirectResponse
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal);
        }

        Services::tmdbSetup()->remove($this->actorId(), $this->address());

        return $this->done(self::ADDRESS, lang('Admin.setup.tmdb.removed'));
    }
}
