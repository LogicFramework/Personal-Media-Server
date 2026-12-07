<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

final class NoArtwork implements Artwork
{
    public function urls(array $titleIds, string $kind): array
    {
        return [];
    }

    public function collectionUrls(array $collectionIds, string $kind): array
    {
        return [];
    }
}
