<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use Config\Database;
use Modules\Catalog\Services\Artwork;
use Modules\Catalog\Services\ArtworkFile;
use Modules\Metadata\Repositories\ImageRepository;

/**
 * Gives the catalog pages the addresses of local pictures. Only titles whose
 * metadata is current have one, so a renamed title never shows an old picture.
 * A collection has the pictures its movies' lookups gave it.
 */
final class TitleArtwork implements Artwork
{
    public function urls(array $titleIds, string $kind): array
    {
        $matched = service('catalogMetadata')->matched($titleIds);

        return array_map(
            static fn (int $id): string => '/images/' . $id,
            (new ImageRepository(Database::connect()))->ofTitles($matched, $kind),
        );
    }

    public function file(int $titleId, string $kind): ?ArtworkFile
    {
        $images = new ImageRepository(Database::connect());
        $store  = service('artworkStore');
        $id     = $images->ofTitles(service('catalogMetadata')->matched([$titleId]), $kind)[$titleId] ?? null;
        $image  = $id === null ? null : $images->find((int) $id);

        if ($store === null || $image === null || ! $store->exists($image['local_name'])) {
            return null;
        }

        return new ArtworkFile($store->accelUri($image['local_name']), str_ends_with($image['local_name'], '.png') ? 'image/png' : 'image/jpeg');
    }

    public function collectionUrls(array $collectionIds, string $kind): array
    {
        return array_map(
            static fn (int $id): string => '/images/' . $id,
            (new ImageRepository(Database::connect()))->ofCollections($collectionIds, $kind),
        );
    }

    public function signed(string $address, int $accountId): ?string
    {
        if (preg_match('#^/images/([1-9]\d{0,17})$#D', $address, $image) !== 1) {
            return null;
        }

        $value = service('artworkSignature')->sign((int) $image[1], $accountId);

        return $value === null ? null : '/artwork/' . $value;
    }
}
