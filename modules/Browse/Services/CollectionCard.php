<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\Rules\WatchState;

/**
 * A collection as a list shows it, with the profile's state of its movies.
 */
final readonly class CollectionCard
{
    /**
     * @param int      $parts   movies of the collection the account may see
     * @param int      $watched of them watched to the end
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $parts,
        public int $watched,
        public string $url,
        public ?string $poster = null,
        public WatchState $state = WatchState::Unwatched,
    ) {
    }

    /** Movies still to be watched. */
    public function remaining(): int
    {
        return $this->parts - $this->watched;
    }
}
