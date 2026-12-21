<?php

declare(strict_types=1);

namespace Modules\Library\Nfo;

/**
 * What an NFO file describes, as its root element (or the address in it) says.
 */
enum NfoKind: string
{
    case Movie   = 'movie';
    case Show    = 'tvshow';
    case Episode = 'episode';

    /** Only an address of a record that does not say whether it is a movie or a show (an IMDb page). */
    case Link = 'link';
}
