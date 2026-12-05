<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

use Modules\Metadata\Data\SearchResult;

final readonly class MatchResult
{
    /**
     * @param list<ScoredCandidate> $candidates Best first.
     */
    public function __construct(
        public MatchStatus $status,
        public array $candidates,
        public ?ReviewReason $reason = null,
    ) {
    }

    /**
     * The record that may be applied automatically. Null unless the status is
     * Matched, so a doubtful candidate cannot be applied by accident.
     */
    public function accepted(): ?SearchResult
    {
        return $this->status === MatchStatus::Matched ? ($this->candidates[0]->result ?? null) : null;
    }
}
