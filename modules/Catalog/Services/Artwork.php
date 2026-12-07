<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * Where the pages get pictures from. Implemented by a module the catalog does
 * not depend on; without one, titles show a flat tile.
 */
interface Artwork
{
    public const POSTER   = 'poster';
    public const BACKDROP = 'backdrop';
    public const STILL    = 'still';

    /**
     * @param list<int> $titleIds
     * @param string    $kind     one of the constants above
     *
     * @return array<int, string> address on this server by title id, for the titles that have one
     */
    public function urls(array $titleIds, string $kind): array;

    /**
     * @param list<int> $collectionIds
     * @param string    $kind          POSTER or BACKDROP
     *
     * @return array<int, string> address on this server by collection id, for the collections that have one
     */
    public function collectionUrls(array $collectionIds, string $kind): array;
}
