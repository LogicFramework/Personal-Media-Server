<?php

declare(strict_types=1);

namespace Modules\Metadata\Controllers;

use App\Controllers\BaseController;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Shield\Entities\User;
use Config\Database;
use Modules\Identity\Services\AccountService;
use Modules\Library\Services\Actor;
use Modules\Metadata\Repositories\ImageRepository;

/**
 * Local artwork (MET-02). The picture of a title or collection the account may
 * not see is answered like one that does not exist; Nginx delivers the bytes.
 */
class ImageController extends BaseController
{
    public function show(string $id): ResponseInterface
    {
        $store = service('artworkStore');
        $image = strlen($id) <= 18 ? (new ImageRepository(Database::connect()))->find((int) $id) : null;

        /** @var User $account The global filter guarantees a signed-in account. */
        $account = auth()->user();
        $actor   = new Actor((int) $account->id, $account->inGroup(AccountService::ROLE_ADMIN));

        if (
            $store === null || $image === null || ! $store->exists($image['local_name'])
            || ! $this->mayShow($actor, $image)
        ) {
            throw PageNotFoundException::forPageNotFound();
        }

        // setHeader() merges into the framework's default Cache-Control, so drop it first.
        return $this->response
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=86400')
            ->setHeader('Content-Type', str_ends_with($image['local_name'], '.png') ? 'image/png' : 'image/jpeg')
            ->setHeader('X-Accel-Redirect', $store->accelUri($image['local_name']));
    }

    /**
     * @param array{title_id: int|null, collection_id: int|null, local_name: string} $image
     */
    private function mayShow(Actor $actor, array $image): bool
    {
        if ($image['title_id'] !== null) {
            return service('catalog')->find($actor, $image['title_id']) !== null;
        }

        return $image['collection_id'] !== null && service('catalogCollections')->find($actor, $image['collection_id']) !== null;
    }
}
