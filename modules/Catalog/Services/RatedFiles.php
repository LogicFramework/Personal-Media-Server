<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Config\Database;
use Modules\Catalog\Repositories\TitleRepository;
use Modules\Library\Services\AgeLimit;
use Modules\Library\Services\FileGate;

/**
 * Library's question "may this file play under an age limit" (PRO-05): only if every movie or
 * show it plays is allowed, episodes counting with the rating of their show. A file that plays
 * no title has no rating. Registered with Library through Config/Registrar.php.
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
}
