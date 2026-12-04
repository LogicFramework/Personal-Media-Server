<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

enum TitleKind: string
{
    case Movie = 'movie';
    case Show  = 'show';
}
