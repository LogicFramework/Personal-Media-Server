<?php

declare(strict_types=1);

namespace Modules\Discovery\Services\Rules;

/**
 * What leads a suggestion: its section on the Discover page, and what the Home row varies by.
 * Tried in this order (§8, Reasons).
 */
enum ReasonKind: string
{
    case Collection = 'collection';
    case Similar    = 'similar';
    case People     = 'people';
    case Genres     = 'genres';
    case Rated      = 'rated';
}
