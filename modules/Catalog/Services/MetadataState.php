<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * The titles.metadata_status column.
 */
enum MetadataState: string
{
    /** Not looked up yet, or the recognized name changed since. */
    case Pending = 'pending';

    case Matched = 'matched';

    /** Candidates wait for a person to choose (REC-05). */
    case Review = 'review';

    /** The source knows nothing under this name; also waits for a person. */
    case None = 'none';

    /** The source's answer was unusable; tried again later. */
    case Failed = 'failed';
}
