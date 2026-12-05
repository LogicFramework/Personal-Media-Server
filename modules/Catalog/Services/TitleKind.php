<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * The titles.kind column.
 */
enum TitleKind: string
{
    case Movie   = 'movie';
    case Show    = 'show';
    case Season  = 'season';
    case Episode = 'episode';
}
