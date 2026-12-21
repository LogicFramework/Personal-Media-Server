<?php

declare(strict_types=1);

namespace Modules\Browse\Controllers\Api;

use CodeIgniter\HTTP\ResponseInterface;
use Modules\Browse\Services\Card;

/**
 * A credited person and their titles on this server (docs/API.md).
 */
class PersonController extends CatalogApiController
{
    public function show(string $id): ResponseInterface
    {
        $actor = $this->actor();
        $page  = service('personPages')->of($actor, $this->profile()->id, $this->id($id), service('language')->getLocale());

        if ($page === null) {
            return $this->notFound();
        }

        $presenter = service('apiPresenter');
        $person    = $page['person'];

        return $this->response->setJSON([
            'id'             => $person['id'],
            'name'           => $person['name'],
            'photo'          => $presenter->image($person['photo'], $actor->userId),
            'biography'      => $person['biography'],
            'birthday'       => $person['birthday'],
            'deathday'       => $person['deathday'],
            'place_of_birth' => $person['placeOfBirth'],
            'tmdb_url'       => $page['links']['tmdb'],
            'imdb_url'       => $page['links']['imdb'],
            'jobs'           => $page['jobs'],
            'titles'         => array_map(static fn (Card $card): array => $presenter->card($card, $actor->userId) + [
                'character' => $page['roles'][$card->id] ?? null,
            ], $page['cards']),
            'filmography'    => $page['elsewhere'] === null ? null : array_merge([], ...array_map(
                static fn (array $group): array => array_map(static fn (array $entry): array => [
                    'kind'      => $group['kind'],
                    'role'      => $group['role'],
                    'name'      => $entry['name'],
                    'year'      => $entry['year'],
                    'character' => $entry['character'],
                    'episodes'  => $entry['episodes'],
                    'title_id'  => $entry['titleId'],
                ], $group['entries']),
                $page['elsewhere'],
            )),
        ]);
    }
}
