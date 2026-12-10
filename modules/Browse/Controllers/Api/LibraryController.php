<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Library\Services\Library;

/**
 * The libraries of the account, and what the lists of its titles can be narrowed to.
 */
class LibraryController extends CatalogApiController
{
    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->paging();
        $libraries        = service('libraryAccess')->visible($this->actor());

        return $this->paged(
            array_map(
                static fn (Library $library): array => [
                    'id'      => $library->id,
                    'name'    => $library->name,
                    'kind'    => $library->kind->value,
                    'enabled' => $library->enabled,
                ],
                array_slice($libraries, ($page - 1) * $perPage, $perPage),
            ),
            $page,
            $perPage,
            count($libraries),
        );
    }

    public function genres(): ResponseInterface
    {
        $kind = $this->kind();

        if ($kind === null) {
            return $this->kindRefused();
        }

        $genres = [];

        foreach (service('titleList')->genres($this->actor(), $kind) as $id => $name) {
            $genres[] = ['id' => $id, 'name' => $name];
        }

        return $this->whole($genres);
    }

    public function years(): ResponseInterface
    {
        $kind = $this->kind();

        if ($kind === null) {
            return $this->kindRefused();
        }

        return $this->whole(service('catalogBrowser')->years($this->actor(), $kind));
    }

    /**
     * A short list in one page.
     *
     * @param list<mixed> $data
     */
    private function whole(array $data): ResponseInterface
    {
        return $this->paged($data, 1, count($data), count($data));
    }
}
