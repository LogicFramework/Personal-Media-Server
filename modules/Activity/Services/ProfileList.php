<?php

declare(strict_types=1);

namespace Modules\Activity\Services;

/**
 * A list a profile keeps of movies and shows (ACT-02).
 */
enum ProfileList: string
{
    case Favorites = 'favorites';
    case Watchlist = 'watchlist';

    public function table(): string
    {
        return $this === self::Favorites ? 'favorites' : 'watchlist_items';
    }
}
