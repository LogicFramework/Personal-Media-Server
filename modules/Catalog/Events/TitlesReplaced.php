<?php

declare(strict_types=1);

namespace Modules\Catalog\Events;

/**
 * Payload of the "catalog_titles_replaced" event: a file now plays other movies
 * or episodes than before, and the ones it left have no file any more (LIB-07).
 *
 * Unlike the library events it is triggered inside the transaction that changes
 * the links, so what a listener stores about a title moves together with them.
 * A listener only writes to the default database connection.
 */
final readonly class TitlesReplaced
{
    public const EVENT = 'catalog_titles_replaced';

    /** @param array<int, non-empty-list<int>> $replacements the titles that took over, by the title left behind */
    public function __construct(public array $replacements)
    {
    }
}
