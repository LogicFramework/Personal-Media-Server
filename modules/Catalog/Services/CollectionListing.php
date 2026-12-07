<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * One page of the list of collections.
 */
final readonly class CollectionListing
{
    /**
     * @param list<CollectionEntry> $entries
     */
    public function __construct(
        public array $entries,
        public int $total,
        public int $page,
        public int $pages,
    ) {
    }
}
