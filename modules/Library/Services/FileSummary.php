<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * What a page about a title says about one of its files.
 */
final readonly class FileSummary
{
    public function __construct(
        public int $id,
        public string $name,
        public string $status,
        public ?int $durationMs,
    ) {
    }
}
