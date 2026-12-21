<?php

declare(strict_types=1);

namespace Modules\Library\Services;

/**
 * What the titles a media file plays allow. Library knows files, not what they show: Catalog,
 * which knows the titles, their grants and their ratings, registers the implementation through
 * its Config/Registrar.php (ARCHITECTURE §3).
 */
interface FileGate
{
    /**
     * Which files an age limit leaves playable (PRO-05).
     *
     * @param list<int> $fileIds
     *
     * @return list<int> those of the files the limit allows, in the order given
     */
    public function allowed(AgeLimit $limit, array $fileIds): array;

    /**
     * Which files grants of single movies, series and collections give (PRO-04): those of which
     * every movie and show they play is given, in a library that is enabled. A file that plays no
     * title is given by none.
     *
     * @param list<array{scope: string, id: int}> $scopes as LibraryAccess::titleScopes() returns them
     * @param list<int>                           $fileIds
     *
     * @return list<int> those of the files the grants give, in the order given
     */
    public function granted(array $scopes, array $fileIds): array;
}
