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

    /** The assistant again, from its first step; what it already did stays done. */
    public function again(): RedirectResponse
    {
        return redirect()->to('/welcome/library');
    }

    public function saveTmdb(): RedirectResponse
    {
        $token = trim(mb_substr($this->field('tmdb_token'), 0, 1001));
        $error = Services::tmdbSetup()->save($this->actorId(), $token, $this->address());

        if ($error !== null) {
            // The token is never put back into the page.
            return $this->failed(self::ADDRESS, $error);
        }

        return $this->done(self::ADDRESS, lang('Admin.setup.tmdb.saved'));
    }

    public function removeTmdb(): RedirectResponse
    {
        Services::tmdbSetup()->remove($this->actorId(), $this->address());

        return $this->done(self::ADDRESS, lang('Admin.setup.tmdb.removed'));
    }
}
