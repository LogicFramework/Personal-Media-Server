<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Config\Database;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Library\Services\AgeLimit;
use Modules\Library\Services\FileGate;

/**
 * Library's questions about what a file plays, answered as the catalog decides what an account
 * sees (VisibleScope): a file may play only if every movie or show it plays is allowed, episodes
 * counting as their show. Under an age limit (PRO-05) a file that plays no title has no rating;
 * under grants of single movies, series and collections (PRO-04) it is given by none.
 * Registered with Library through Config/Registrar.php.
 */
final class RatedFiles implements FileGate
{
    private readonly TitleRepository $titles;

    public function __construct(?TitleRepository $titles = null)
    {
        $this->titles = $titles ?? new TitleRepository(Database::connect());
    }

    public function allowed(AgeLimit $limit, array $fileIds): array
    {
        $ages = $this->titles->ageOfFiles($fileIds);

        return array_values(array_filter($fileIds, static function (int $id) use ($limit, $ages): bool {
            foreach ($ages[$id] ?? [null] as $age) {
                if (! $limit->allows($age)) {
                    return false;
                }
            }

            return true;
        }));
    }

    public function granted(array $scopes, array $fileIds): array
    {
        if ($scopes === [] || $fileIds === []) {
            return [];
        }

        $tops = $this->titles->topsOfFiles($fileIds);
        $ids  = array_keys(array_replace([], ...array_values($tops)));
        // The same rule as the catalog's, asked only of the movies and shows these files play.
        $given = $this->titles->grantedTops($scopes, $ids);

        return array_values(array_filter(
            $fileIds,
            static fn (int $id): bool => isset($tops[$id]) && array_diff_key($tops[$id], $given) === [],
        ));
    }
}
