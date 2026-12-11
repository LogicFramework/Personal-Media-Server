<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Browse\Services\Card;
use Modules\Browse\Services\CollectionCard;
use Modules\Browse\Services\ListFilters;
use Modules\Browse\Services\SearchResults;
use Modules\Catalog\Services\Title;

/**
 * Search by title, original title and actor, grouped as the search page.
 */
class SearchController extends CatalogApiController
{
    public function index(): ResponseInterface
    {
        $query = $this->request->getGet();
        $text  = ListFilters::fromQuery(is_array($query) ? $query : [])->text;
        $actor = $this->actor();
        $found = mb_strlen($text) < SearchResults::MIN_TEXT
            ? ['collections' => [], 'movies' => [], 'shows' => [], 'episodes' => [], 'people' => []]
            : service('searchResults')->find($actor, $this->profile()->id, $text);

        $presenter = service('apiPresenter');
        $card      = static fn (Card $card): array => $presenter->card($card, $actor->userId);

        return $this->response->setJSON([
            'collections' => array_map(
                static fn (CollectionCard $collection): array => $presenter->collection($collection, $actor->userId),
                $found['collections'],
            ),
            'movies'   => array_map($card, $found['movies']),
            'shows'    => array_map($card, $found['shows']),
            'episodes' => array_map(
                static fn (array $hit): array => $presenter->ref($hit['episode'], $hit['show']),
                $found['episodes'],
            ),
            'people' => array_map(
                static fn (array $person): array => [
                    'name'   => $person['name'],
                    'titles' => array_map(static fn (Title $title): array => $presenter->ref($title, null), $person['titles']),
                ],
                $found['people'],
            ),
        ]);
    }
}
