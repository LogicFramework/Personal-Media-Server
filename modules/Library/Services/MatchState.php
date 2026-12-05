<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * The media_files.match_status column: how a file relates to the catalog.
 */
enum MatchState: string
{
    /** Not linked yet, or to be looked at again. */
    case Pending = 'pending';
    case Matched = 'matched';
    /** Unrecognized, or linked on a guess that deserves a look (REC-05). */
    case Review = 'review';
    /** Set by a person; automation leaves it alone (REC-07). */
    case Manual  = 'manual';
    case Ignored = 'ignored';
}
