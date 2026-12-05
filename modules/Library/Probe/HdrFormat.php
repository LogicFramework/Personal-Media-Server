<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

enum HdrFormat: string
{
    case Hdr10       = 'hdr10';
    case Hlg         = 'hlg';
    case DolbyVision = 'dolby_vision';
}
