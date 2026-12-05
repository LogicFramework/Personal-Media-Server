<?php

declare(strict_types=1);

namespace Modules\Jobs\Services;

enum JobStatus: string
{
    case Queued    = 'queued';
    case Running   = 'running';
    case Done      = 'done';
    case Failed    = 'failed';
    case Cancelled = 'cancelled';
}
