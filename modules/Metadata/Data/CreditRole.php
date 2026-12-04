<?php

declare(strict_types=1);

namespace Modules\Metadata\Data;

enum CreditRole: string
{
    case Actor    = 'actor';
    case Director = 'director';
    case Writer   = 'writer';
}
