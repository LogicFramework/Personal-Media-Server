<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

enum MatchStatus: string
{
    /** Confident enough to apply without asking. */
    case Matched = 'matched';

    /** Candidates exist but an administrator has to choose (REC-05). */
    case NeedsReview = 'needs_review';

    /** Nothing found; also belongs in the review queue (REC-05). */
    case NoCandidates = 'no_candidates';
}
