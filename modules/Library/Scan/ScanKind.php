<?php

declare(strict_types=1);

namespace Modules\Library\Scan;

/**
 * The scan_runs.kind column.
 */
enum ScanKind: string
{
    /** Reads every file again. */
    case Full = 'full';

    /** Processes only what is new, changed or unfinished (LIB-04). */
    case Incremental = 'incremental';
}
