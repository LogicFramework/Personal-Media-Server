<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * Orders of a list of movies or shows (BRW-03).
 */
enum BrowseSort: string
{
    case Name = 'name';
    /** Newest release first. */
    case Year = 'year';
    /** Newest addition first; a show counts from its latest episode. */
    case Added = 'added';
    /** Best rated first. */
    case Rating = 'rating';
    /** By a time the caller gives per title, latest first: last watched, or added to a list. */
    case Ranked = 'played';
}
