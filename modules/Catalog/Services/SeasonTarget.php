<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A season of a matched show that has something not looked up yet.
 */
final readonly class SeasonTarget
{
    /**
     * @param array<int, int> $episodes title id by episode number, those with files
     */
    public function __construct(
        public int $id,
        public int $showTmdbId,
        public int $number,
        public array $episodes,
    ) {
    }
}
