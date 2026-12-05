<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

/**
 * The scan_runs.status column.
 */
enum ScanStatus: string
{
    case Running   = 'running';
    case Completed = 'completed';

    /** Finished, but part of the library could not be examined. */
    case Incomplete = 'incomplete';

    case Failed    = 'failed';
    case Cancelled = 'cancelled';

    public function finished(): bool
    {
        return $this === self::Completed || $this === self::Incomplete;
    }
}
