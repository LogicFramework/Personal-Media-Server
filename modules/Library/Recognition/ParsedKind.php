<?php

declare(strict_types=1);

namespace Modules\Library\Recognition;

enum ParsedKind: string
{
    case Movie        = 'movie';
    case Episode      = 'episode';
    case Unrecognized = 'unrecognized';
}
