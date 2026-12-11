<?php

declare(strict_types=1);

namespace Modules\Library\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Library\Services\FolderGrant;

/**
 * Where an administrator says which folders an account may build libraries
 * from (LIB-12), for apps. The routes require an administrator.
 */
class FolderAccessController extends ManagementController
{
    public function index(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $grants    = service('libraryAccess')->allGrants($this->actor());
            $accounts  = service('accounts')->all();
            $usernames = array_column($accounts, 'username', 'id');
            $members   = array_values(array_filter($accounts, static fn (array $a): bool => ! $a['isAdmin']));

            return $this->response->setJSON([
                'grants' => array_map(static fn (FolderGrant $grant): array => [
                    'id'         => $grant->id,
                    'account_id' => $grant->userId,
                    'username'   => $usernames[$grant->userId] ?? '',
                    'root'       => $grant->rootKey,
                    // Listed even if it is not text, so that it can be taken away.
                    'path' => mb_scrub($grant->relativePath, 'UTF-8'),
                ], $grants),
                'accounts' => array_map(
                    static fn (array $a): array => ['id' => $a['id'], 'username' => $a['username']],
                    $members,
                ),
            ]);
        });
    }

    public function grant(): ResponseInterface
    {
        return $this->handle(function (): ResponseInterface {
            $this->confirmed();

            $body    = $this->body();
            $account = $body['account_id'] ?? null;

            service('libraryAccess')->grant(
                $this->actor(),
                is_int($account) ? $account : 0,
                $this->text($body, 'root'),
                $this->folderPath($body),
            );

            return $this->noContent();
        });
    }

    public function revoke(string $id): ResponseInterface
    {
        return $this->handle(function () use ($id): ResponseInterface {
            $this->confirmed();

            return $this->response->setJSON([
                'disabled_libraries' => service('libraryAccess')->revoke($this->actor(), $this->id($id)),
            ]);
        });
    }
}
