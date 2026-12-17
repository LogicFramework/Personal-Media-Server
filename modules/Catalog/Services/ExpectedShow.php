<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A show whose list of episodes is to be asked for again, with what is stored of it.
 */
final readonly class ExpectedShow
{
    /**
     * @param array<int, int> $seasons episodes stored, by season number
     */
    public function __construct(
        public int $id,
        public int $tmdbId,
        public array $seasons,
    ) {
    }
}
