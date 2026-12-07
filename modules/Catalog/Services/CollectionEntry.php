<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A collection in a list, with the movies of it that the account may see.
 */
final readonly class CollectionEntry
{
    /**
     * @param list<int> $movieIds in release order
     */
    public function __construct(public Collection $collection, public array $movieIds)
    {
    }
}
