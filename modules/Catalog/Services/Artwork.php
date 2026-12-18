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
    public const LOGO     = 'logo';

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

    /**
     * An address of the same picture for a reader that is not signed in (an app
     * loading images): it works for this account only and for a limited time,
     * and access is checked again when it is used.
     *
     * @param string $address one that urls() or collectionUrls() returned
     *
     * @return string|null null for anything else, and when no address can be signed
     */
    public function signed(string $address, int $accountId): ?string;

    /**
     * The picture of a title itself, for a reader that cannot use the addresses
     * above because it is not signed in (a playback grant). The caller has
     * checked the access to the title.
     *
     * @param string $kind one of the constants above
     */
    public function file(int $titleId, string $kind): ?ArtworkFile;
}
