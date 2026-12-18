<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Browse\Services\Card;
use Modules\Browse\Services\CollectionCard;
use Modules\Browse\Services\ListFilters;

/**
 * The collections of movies and one of them.
 */
class CollectionController extends CatalogApiController
{
    public function index(): ResponseInterface
    {
        [$page, $perPage] = $this->paging();
        $actor            = $this->actor();
        $query            = $this->request->getGet();
        $text             = ListFilters::fromQuery(is_array($query) ? $query : [])->text;
        $listing          = service('catalogCollections')->page($actor, $text, $page, $perPage);

        // A page past the end is empty here; the web list shows its last page instead.
        $cards     = service('collectionCards')->of($this->profile()->id, $page > $listing->pages ? [] : $listing->entries);
        $presenter = service('apiPresenter');

        return $this->paged(
            array_map(static fn (CollectionCard $card): array => $presenter->collection($card, $actor->userId), $cards),
            $page,
            $perPage,
            $listing->total,
        );
    }

    public function show(string $id): ResponseInterface
    {
        $actor = $this->actor();
        $found = service('catalogCollections')->find($actor, $this->id($id));

        if ($found === null) {
            return $this->notFound();
        }

        $page      = service('collectionPages')->of($actor, $this->profile()->id, $found);
        $presenter = service('apiPresenter');
        $card      = static fn (Card $card): array => $presenter->card($card, $actor->userId);
        $summary   = $page['summary'];

        return $this->response->setJSON([
            'id'       => $summary->id,
            'name'     => $summary->name,
            'overview' => $page['collection']->overview,
            'poster'   => $presenter->image($page['poster'], $actor->userId),
            'backdrop' => $presenter->image($page['backdrop'], $actor->userId),
            'state'    => $summary->state->value,
            'movies'   => $summary->parts,
            'watched'  => $summary->watched,
            'next'     => $page['next'] === null ? null : $card($page['next']),
            'items'    => array_map($card, $page['cards']),
            'missing'  => $page['missing'],
        ]);
    }
}
