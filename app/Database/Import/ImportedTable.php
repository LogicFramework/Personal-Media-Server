<?php

declare(strict_types=1);

namespace App\Database\Import;

/** One line of the import report. */
final class ImportedTable
{
    public function __construct(
        public readonly string $table,
        public readonly int $source,
        public readonly int $copied,
        public readonly bool $skipped,
    ) {
    }
}
