<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

/**
 * What a person did in a title, as far as suggestions care.
 */
final readonly class PersonCredit
{
    /**
     * @param int      $tmdbId   the person's TMDB id
     * @param string   $role     "actor", "director" or "writer"
     * @param int|null $order    billing position of an actor, 0 first
     * @param int|null $episodes in how many episodes of a show, where no position is known
     */
    public function __construct(
        public int $tmdbId,
        public string $role,
        public ?int $order,
        public ?int $episodes,
    ) {
    }
}
