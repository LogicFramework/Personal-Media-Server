<?php

declare(strict_types=1);

namespace Modules\Catalog\Events;

/**
 * Announced after files of a library were linked to titles, once the rows are
 * committed. A listener runs inside the link job, so it should only queue work.
 */
final readonly class TitlesLinked
{
    public const EVENT = 'catalog_titles_linked';

    public function __construct(public int $libraryId)
    {
    }
}
