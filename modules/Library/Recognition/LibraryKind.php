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

    /** Movies and shows together: every file is told apart by its name and folders. */
    case Mixed  = 'mixed';
}
