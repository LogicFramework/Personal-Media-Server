<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

final readonly class AggregateState
{
    public function __construct(
        public WatchState $state,
        public int $total,
        public int $watched,
        public int $partial,
    ) {
    }

    /** Episodes still to be finished, shown on show and season cards. */
    public function remaining(): int
    {
        return $this->total - $this->watched;
    }
}
