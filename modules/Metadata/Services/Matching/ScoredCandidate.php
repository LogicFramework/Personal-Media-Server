<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

use Modules\Metadata\Data\SearchResult;

final readonly class ScoredCandidate
{
    public function __construct(
        public SearchResult $result,
        public float $score,
        public float $titleSimilarity,
    ) {
    }
}
