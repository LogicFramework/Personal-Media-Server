<?php

declare(strict_types=1);

namespace Modules\Sources\Rules;

use Modules\Sources\Discovery\ExternalItem;

/**
 * What a rule set made of one page.
 */
final class Extraction
{
    /**
     * @param list<ExternalItem> $items   the items that have a name and an address
     * @param int                $nodes   elements the item selector matched
     * @param array<string, int> $filled  per field, how many matched items gave a value
     * @param int                $unreadable values that were found but could not be parsed (a date, say)
     */
    public function __construct(
        public readonly array $items,
        public readonly int $nodes,
        public readonly array $filled,
        public readonly int $unreadable,
        public readonly ?string $nextUrl,
    ) {
    }
}
