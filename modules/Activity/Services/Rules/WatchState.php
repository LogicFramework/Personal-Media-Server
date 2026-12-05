<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

enum WatchState: string
{
    /** Never stored: a title without a progress row is unwatched. */
    case Unwatched = 'unwatched';
    case Partial = 'partial';
    case Watched = 'watched';
}
