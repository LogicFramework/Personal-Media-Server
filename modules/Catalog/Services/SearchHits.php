<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * Titles found by a search, each list closest first.
 */
final readonly class SearchHits
{
    /**
     * @param list<Title>                              $movies
     * @param list<Title>                              $shows
     * @param list<array{episode: Title, showId: int}> $episodes
     */
    public function __construct(
        public array $movies,
        public array $shows,
        public array $episodes,
    ) {
    }
}
