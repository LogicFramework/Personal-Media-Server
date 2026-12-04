<?php

declare(strict_types=1);

namespace Modules\Metadata\Services\Matching;

use Modules\Metadata\Data\TitleKind;

/**
 * What recognition knows about a title before it is matched.
 */
final readonly class MatchQuery
{
    public function __construct(
        public TitleKind $kind,
        public string $title,
        public ?int $year = null,
    ) {
    }
}
