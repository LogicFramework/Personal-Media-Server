<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

/**
 * The libraries.kind column.
 */
enum LibraryKind: string
{
    case Movies = 'movies';
    case Shows  = 'shows';
}
