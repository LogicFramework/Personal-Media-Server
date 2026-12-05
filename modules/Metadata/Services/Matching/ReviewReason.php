<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

enum ReviewReason: string
{
    case TitleMismatch = 'title_mismatch';
    case YearMismatch  = 'year_mismatch';
    case LowScore      = 'low_score';
    case Ambiguous     = 'ambiguous';

    /** Another title of the library already is this record. */
    case Duplicate = 'duplicate';
}
