<?php

declare(strict_types=1);

namespace Modules\Metadata\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Modules\Identity\Services\AccountService;
use Modules\Library\Services\Actor;

/**
 * Local artwork (MET-02). The picture of a title or collection the account may
 * not see is answered like one that does not exist; Nginx delivers the bytes.
 */
class ImageController extends BaseController
{
    public function show(string $id): ResponseInterface
    {
        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();
        $actor   = new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));
        $file    = strlen($id) <= 18 ? service('artworkAccess')->find($actor, (int) $id) : null;

        if ($file === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        // setHeader() merges into the framework's default Cache-Control, so drop it first.
        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('Content-Type', $file->contentType)
            ->setHeader('X-Accel-Redirect', $file->accelUri);
    }
}
