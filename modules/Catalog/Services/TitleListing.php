<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * One page of a list of movies or shows.
 */
final readonly class TitleListing
{
    /**
     * @param list<Title> $titles
     */
    public function __construct(
        public array $titles,
        public int $total,
        public int $page,
        public int $pages,
    ) {
    }
}
