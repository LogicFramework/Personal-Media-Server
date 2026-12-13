<?php

declare(strict_types=1);

namespace Modules\Catalog\Services;

use Modules\Catalog\Repositories\TitleRepository;
use Modules\Catalog\Support\Scope;
use Modules\Library\Services\Actor;
use Modules\Library\Services\Library;
use Modules\Library\Services\LibraryAccess;

/**
 * The one answer to "what may this account browse": whole libraries from library and "all"
 * grants, plus single movies and shows from movie, series and collection grants. Everything that
 * lists, searches, counts, opens or plays titles asks here, so one policy covers them all.
 */
class VisibleScope
{
    public function __construct(
        private readonly LibraryAccess $access,
        private readonly TitleRepository $titles,
    ) {
    }

    /**
     * @param int|null $libraryId only what lies in this library
     *
     * @return list<int> see Scope
     */
    public function of(Actor $actor, ?int $libraryId = null, bool $enabledOnly = false): array
    {
        $scope = [];

        foreach ($this->access->visible($actor) as $library) {
            if (($libraryId === null || $library->id === $libraryId) && (! $enabledOnly || $library->enabled)) {
                $scope[] = $library->id;
            }
        }

        foreach ($this->granted($actor) as $topId => $titleLibrary) {
            if ($libraryId === null || $titleLibrary === $libraryId) {
                $scope[] = Scope::title($topId);
            }
        }

        return $scope;
    }

    /**
     * Libraries that hold something the account may see, whole or in part.
     *
     * @return list<Library>
     */
    public function libraries(Actor $actor): array
    {
        return $this->access->visible($actor);
    }

    /**
     * Single movies and shows given on their own: title id => library id.
     *
     * @return array<int, int>
     */
    public function granted(Actor $actor): array
    {
        return $this->titles->grantedTops($this->access->titleScopes($actor));
    }
}
