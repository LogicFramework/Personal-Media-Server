<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

/**
 * A statement that selects title ids, for another module to place inside its own
 * as "... IN (<sql>)". It saves handing every id over and back; what the ids are
 * limited to stays the catalog's decision.
 */
final readonly class TitleSubquery
{
    /**
     * @param list<mixed> $binds of the placeholders in $sql
     */
    public function __construct(public string $sql, public array $binds)
    {
    }
}
