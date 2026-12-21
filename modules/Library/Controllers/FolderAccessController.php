<?php

declare(strict_types=1);

namespace Modules\Library\Controllers;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Library\Services\LibraryException;

/**
 * Where an administrator says which folders an account may build libraries
 * from (LIB-12). The routes require an administrator.
 */
class FolderAccessController extends WebController
{
    private const ADDRESS = '/admin/folders';

    public function index(): ResponseInterface|string
    {
        $folders = service('folderAccess');
        $query   = $this->folderQuery();
        $folder = null;

        try {
            $grants = service('folderGrants')->allGrants($this->actor());

            if ($query['root'] !== '') {
                $folder = $folders->browse(null, $query['root'], $query['path']);
            }
        } catch (LibraryException $e) {
            return $e->errorCode === 'forbidden' ? $this->refused($e) : $this->failed(self::ADDRESS, $e->getMessage());
        }

        $accounts = service('accounts')->all();

        return view('Modules\Library\Views\admin\folders', [
            'title'         => lang('Library.web.access'),
            'grants'        => $grants,
            'usernames'     => array_column($accounts, 'username', 'id'),
            'members'       => array_values(array_filter($accounts, static fn (array $a): bool => ! $a['isAdmin'])),
            'folder'        => $folder,
            'starts'        => $folders->startingPoints(null),
            'hasRoots'      => $folders->hasMediaRoots(),
            'address'       => self::ADDRESS,
            'needsPassword' => ! service('signIn')->isPasswordRecentlyConfirmed(),
        ]);
    }

    public function grant(): ResponseInterface
    {
        $back = self::ADDRESS . '?' . http_build_query(['root' => $this->field('root'), 'path' => $this->field('path')]);

        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed($back, $refusal)->withCookies();
        }

        $account = $this->field('account');

        try {
            service('folderGrants')->grant($this->actor(), ctype_digit($account) ? (int) $account : 0, $this->field('root'), $this->field('path'));
        } catch (LibraryException $e) {
            return $this->failed($back, $e->getMessage())->withCookies();
        }

        return $this->done(self::ADDRESS, lang('Library.web.granted'));
    }

    public function revoke(int $id): ResponseInterface
    {
        if (($refusal = $this->unconfirmed()) !== null) {
            return $this->failed(self::ADDRESS, $refusal)->withCookies();
        }

        try {
            $disabled = service('folderGrants')->revoke($this->actor(), $id);
        } catch (LibraryException $e) {
            return $this->failed(self::ADDRESS, $e->getMessage())->withCookies();
        }

        return $this->done(self::ADDRESS, lang('Library.web.revoked', [$disabled]));
    }
}
