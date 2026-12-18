<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\Sync\PersonLookup;
use Modules\Metadata\Services\TitleFacts;

/**
 * The page of a credited person: who they are, as TMDB says, and the movies and shows on this
 * server they are credited in.
 */
class PersonPages
{
    private const TITLES = 200;

    public function __construct(
        private readonly TitleFacts $facts,
        private readonly CatalogBrowser $browser,
        private readonly Cards $cards,
        private readonly PersonLookup $lookup,
    ) {
    }

    /**
     * Opening the page asks for the record of the person when it is missing or old; it is
     * there on a later visit.
     *
     * @return array{
     *     person: array{id: int, name: string, photo: string|null, biography: string|null, birthday: string|null, deathday: string|null, placeOfBirth: string|null},
     *     cards: list<Card>, roles: array<int, string>, pending: bool
     * }|null null for nobody, and for a person none of whose titles the account may see; `roles` by title id
     */
    public function of(Actor $actor, int $profileId, int $personId, string $locale): ?array
    {
        $person = $this->facts->person($personId, $locale);

        if ($person === null || $person['credits'] === []) {
            return null;
        }

        $titles = $this->browser->first(
            $actor,
            new BrowseQuery([TitleKind::Movie, TitleKind::Show], onlyIds: array_keys($person['credits'])),
            self::TITLES,
        );

        if ($titles === []) {
            return null;
        }

        $roles = [];

        foreach ($titles as $title) {
            $characters = array_filter(array_column(
                array_filter($person['credits'][$title->id], static fn (array $credit): bool => $credit['role'] === 'actor'),
                'character',
            ));
            $roles[$title->id] = implode(' / ', array_unique($characters));
        }

        $credits = $person['credits'];
        unset($person['credits']);

        return [
            'person'  => $person,
            'cards'   => $this->cards->of($actor, $profileId, $titles),
            'roles'   => array_filter($roles, static fn (string $role): bool => $role !== ''),
            'jobs'    => array_values(array_unique(array_merge(...array_map(
                static fn (array $list): array => array_column($list, 'role'),
                array_values(array_intersect_key($credits, array_flip(array_map(static fn ($t): int => $t->id, $titles)))),
            )))),
            'pending' => $this->lookup->request($personId) && $person['biography'] === null,
        ];
    }
}
