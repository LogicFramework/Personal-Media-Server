<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Artwork;

use Config\Database;
use Modules\Catalog\Services\Artwork;
use Modules\Metadata\Repositories\ImageRepository;

/**
 * Gives the catalog pages the addresses of local pictures. Only titles whose
 * metadata is current have one, so a renamed title never shows an old picture.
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
}
