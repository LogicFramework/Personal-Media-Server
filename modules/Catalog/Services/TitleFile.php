<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Library\Services\FileSummary;

/**
 * One file that plays a title: a version, or one part of it.
 */
final readonly class TitleFile
{
    public function __construct(
        public FileSummary $file,
        public int $part,
        public ?string $version,
    ) {
    }
}
