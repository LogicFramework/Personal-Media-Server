<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Browse\Services\Card;
use Modules\Browse\Services\ListFilters;

/**
 * The lists of movies and of shows.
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
}
