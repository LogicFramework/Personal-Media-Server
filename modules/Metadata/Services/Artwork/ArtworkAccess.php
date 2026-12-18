<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use Config\Database;
use Modules\Catalog\Services\ArtworkFile;
use Modules\Identity\Services\AccountService;
use Modules\Library\Services\Actor;
use Modules\Metadata\Repositories\ImageRepository;

/**
 * Who gets which stored picture: that of a title or collection the account may
 * see. Asked on every request, by session (/images) and by signed address
 * (/artwork) alike.
 */
final class ArtworkAccess
{
    /** Null for a picture that is not there and for one the actor may not see. */
    public function find(Actor $actor, int $imageId): ?ArtworkFile
    {
        $store = service('artworkStore');
        $image = (new ImageRepository(Database::connect()))->find($imageId);

        if ($store === null || $image === null || ! $store->exists($image['local_name']) || ! $this->mayShow($actor, $image)) {
            return null;
        }

        return new ArtworkFile(
            $store->accelUri($image['local_name']),
            str_ends_with($image['local_name'], '.png') ? 'image/png' : 'image/jpeg',
        );
    }

    /** For a request without a sign-in: the account and its role as they are now. */
    public function forAccount(int $accountId, int $imageId): ?ArtworkFile
    {
        $account = auth()->getProvider()->findById($accountId);

        // Library visibility does not stop a suspended administrator, so that is asked here.
        return $account === null || $account->isBanned() || service('members')->state($accountId) === 'suspended'
            ? null
            : $this->find(new Actor($accountId, $account->inGroup(AccountService::ROLE_ADMIN)), $imageId);
    }

    /**
     * @param array{title_id: int|null, collection_id: int|null, person_id: int|null, local_name: string} $image
     */
    private function mayShow(Actor $actor, array $image): bool
    {
        // A photograph of a person says nothing about what a library holds.
        if ($image['person_id'] !== null) {
            return true;
        }

        if ($image['title_id'] !== null) {
            return service('catalog')->find($actor, $image['title_id']) !== null;
        }

        return $image['collection_id'] !== null && service('catalogCollections')->find($actor, $image['collection_id']) !== null;
    }
}
