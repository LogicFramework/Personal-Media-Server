<?php

declare(strict_types=1);

namespace Modules\Activity\Services\Rules;

use DateTimeImmutable;

final readonly class ContinueEntry
{
    public function __construct(
        public int $titleId,
        public ?int $showId,
        public ContinueKind $kind,
        public int $positionMs,
        public DateTimeImmutable $lastActivityAt,
    ) {
    }
}
