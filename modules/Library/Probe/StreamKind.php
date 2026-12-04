<?php

declare(strict_types=1);

namespace Modules\Library\Probe;

enum StreamKind: string
{
    case Video    = 'video';
    case Audio    = 'audio';
    case Subtitle = 'subtitle';
}
