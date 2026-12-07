<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A collection whose own record (its description) is to be looked up.
 */
final readonly class CollectionTarget
{
    public function __construct(public int $id, public int $tmdbId)
    {
    }
}
