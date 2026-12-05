<?php

declare(strict_types=1);

namespace Modules\Admin\Health;

enum Status: string
{
    case Ok      = 'ok';
    case Warning = 'warning';
    case Failed  = 'failed';
    case Skipped = 'skipped';
}
