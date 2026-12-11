<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Browse\Services\Card;
use Modules\Browse\Services\ListFilters;

/**
 * The lists of movies and of shows, one title and what it holds.
 */
class TitleController extends CatalogApiController
{
    public function index(): ResponseInterface
    {
        $kind = $this->kind();

        if ($kind === null) {
            return $this->kindRefused();
        }

        [$page, $perPage] = $this->paging();
        $actor            = $this->actor();
        $profileId        = $this->profile()->id;
        $query            = $this->request->getGet();
        $filters          = ListFilters::fromQuery(['page' => (string) $page] + (is_array($query) ? $query : []));
        $listing          = service('titleList')->page($actor, $profileId, $kind, $filters, $perPage);

        // A page past the end is empty here; the web list shows its last page instead.
        $cards     = service('titleCards')->of($actor, $profileId, $page > $listing->pages ? [] : $listing->titles);
        $presenter = service('apiPresenter');

        return $this->paged(
            array_map(static fn (Card $card): array => $presenter->card($card, $actor->userId), $cards),
            $page,
            $perPage,
            $listing->total,
        );
    }

    public function show(string $id): ResponseInterface
    {
        $details = service('titleDocuments')->details($this->actor(), $this->profile()->id, $this->id($id));

        return $details === null ? $this->notFound() : $this->response->setJSON($details);
    }

    /** The seasons of a show or the episodes of a season. */
    public function children(string $id): ResponseInterface
    {
        $children = service('titleDocuments')->children($this->actor(), $this->profile()->id, $this->id($id));

        if ($children === null) {
            return $this->notFound();
        }

        [$page, $perPage] = $this->paging();

        return $this->paged(array_slice($children, ($page - 1) * $perPage, $perPage), $page, $perPage, count($children));
    }
}
