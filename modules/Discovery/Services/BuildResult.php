<?php

declare(strict_types=1);

namespace Modules\Discovery\Services;

/**
 * What a build stored, and the TMDB lookups that would make the next one better.
 */
final readonly class BuildResult
{
    /**
     * @param list<array{string, string, int, string|null}> $lookups ["person", "", TMDB id, null] for a
     *        filmography, ["candidate", kind, TMDB id, name or null] for the own record of a title
     *        (its recommendations, or its rating under an age limit)
     */
    public function __construct(
        public int $stored,
        public array $lookups,
    ) {
    }
}
