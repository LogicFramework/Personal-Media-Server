<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * Which media files an age limit leaves playable. Library knows files, not what they show:
 * Catalog, which knows the titles and their ratings, registers the implementation through its
 * Config/Registrar.php (ARCHITECTURE §3).
 */
interface FileGate
{
    /**
     * @param list<int> $fileIds
     *
     * @return list<int> those of the files the limit allows, in the order given
     */
    public function allowed(AgeLimit $limit, array $fileIds): array;
}
