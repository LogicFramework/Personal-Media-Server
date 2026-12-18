<?php

declare(strict_types=1);

namespace Modules\Admin\Controllers;

/**
 * Which movies and shows take most disk, and whether everyone has watched them. Read-only: the
 * server never deletes a media file (rule 1); the administrator removes files by hand.
 */
class StorageController extends AdminController
{
    public function index(): string
    {
        $watched = $this->request->getGet('watched') === '1';

        return $this->page('storage', 'storage', lang('Admin.storage.title'), service('storageReport')->titles($watched) + ['watched' => $watched]);
    }
}
