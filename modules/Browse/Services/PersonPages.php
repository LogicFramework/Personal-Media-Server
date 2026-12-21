<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Activity\Services\TasteMarks;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\Artwork\CandidatePosters;
use Modules\Metadata\Services\Sync\PersonLookup;
use Modules\Metadata\Services\TitleFacts;

/**
 * The page of a credited person: who they are, as TMDB says, the movies and shows on this
 * server they are credited in, and the others TMDB credits them in.
 */
class PersonPages
{
    private const TITLES = 200;

    public function __construct(
        private readonly TitleFacts $facts,
        private readonly CatalogBrowser $browser,
        private readonly Cards $cards,
        private readonly PersonLookup $lookup,
        private readonly CandidatePosters $posters,
        private readonly ?TasteMarks $taste = null,
    ) {
    }

    /**
     * Opening the page asks for the record of the person when it is missing or old; it is
     * there on a later visit.
     *
     * @return array{
     *     person: array{id: int, name: string, photo: string|null, biography: string|null, birthday: string|null, deathday: string|null, placeOfBirth: string|null},
     *     cards: list<Card>, roles: array<int, string>, pending: bool,
     *     elsewhere: list<array{role: string, kind: string, entries: list<array{name: string, year: int|null, character: string|null, episodes: int|null, poster: string|null, url: string|null, titleId: int|null}>}>|null,
     *     links: array{tmdb: string, imdb: string|null}, tmdbId: int, taste: \Modules\Activity\Services\TitleMark|null
     * }|null null for nobody, and for a person none of whose titles the account may see; `roles` by title id;
     *        `elsewhere` is null until TMDB was asked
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

        $credits   = $person['credits'];
        $tmdbId    = $person['tmdbId'];
        $queued    = $this->lookup->request($personId);
        $elsewhere = $person['filmography'] === null ? null : $this->elsewhere($actor, $profileId, $personId, $person['filmography'], $titles);
        $links     = [
            'tmdb' => 'https://www.themoviedb.org/person/' . $person['tmdbId'],
            'imdb' => $person['imdbId'] === null ? null : 'https://www.imdb.com/name/' . $person['imdbId'] . '/',
        ];
        unset($person['credits'], $person['filmography'], $person['tmdbId'], $person['imdbId']);

        return [
            'person'  => $person,
            'cards'   => $this->cards->of($actor, $profileId, $titles),
            'roles'   => array_filter($roles, static fn (string $role): bool => $role !== ''),
            'jobs'    => array_values(array_unique(array_merge(...array_map(
                static fn (array $list): array => array_column($list, 'role'),
                array_values(array_intersect_key($credits, array_flip(array_map(static fn ($t): int => $t->id, $titles)))),
            )))),
            'pending'   => $queued && ($person['biography'] === null || $elsewhere === null),
            'elsewhere' => $elsewhere,
            'links'     => $links,
            'tmdbId'    => $tmdbId,
            'taste'     => $this->taste?->personMark($profileId, $tmdbId),
        ];
    }

    /**
     * A cover of the person's filmography, from this server's own cache: the browser never asks
     * TMDB. Only for an account that may open the person's page, and only a cover that
     * filmography names.
     *
     * @param string $file the file name of a TMDB image path, such as "abc123.jpg"
     *
     * @return string|null the picture's bytes
     */
    public function poster(Actor $actor, int $personId, string $file, string $locale): ?string
    {
        $person = $this->facts->person($personId, $locale);

        if ($person === null || $person['credits'] === [] || ! in_array($file, array_column($person['filmography'] ?? [], 'poster'), true)) {
            return null;
        }

        $visible = $this->browser->first(
            $actor,
            new BrowseQuery([TitleKind::Movie, TitleKind::Show], onlyIds: array_keys($person['credits'])),
            1,
        );

        return $visible === [] ? null : $this->posters->bytes($file);
    }

    /**
     * The filmography without what the page already shows, by what the person did and by kind.
     * An entry that is a title on this server the account may see leads to it; a title in a
     * library the account may not see is listed like one that is nowhere.
     *
     * @param list<array{kind: string, name: string, year: int|null, role: string, character: string|null, poster: string|null, episodes: int|null, titleId: int|null}> $filmography
     * @param list<\Modules\Catalog\Services\Title> $shown the titles in the grid above
     *
     * @return list<array{role: string, kind: string, entries: list<array{name: string, year: int|null, character: string|null, episodes: int|null, poster: string|null, url: string|null, titleId: int|null}>}>
     */
    private function elsewhere(Actor $actor, int $profileId, int $personId, array $filmography, array $shown): array
    {
        $shownIds = array_map(static fn ($title): int => $title->id, $shown);
        $hereIds  = array_values(array_unique(array_diff(array_filter(array_column($filmography, 'titleId')), $shownIds)));
        $urls     = [];

        if ($hereIds !== []) {
            $visible = $this->browser->first($actor, new BrowseQuery([TitleKind::Movie, TitleKind::Show], onlyIds: $hereIds), self::TITLES);

            foreach ($this->cards->of($actor, $profileId, $visible) as $card) {
                $urls[$card->id] = $card->url;
            }
        }

        $groups = [];

        foreach ($filmography as $entry) {
            if (in_array($entry['titleId'], $shownIds, true)) {
                continue;
            }

            $url = $urls[$entry['titleId'] ?? 0] ?? null;

            $groups[$entry['role'] . ':' . $entry['kind']][] = [
                'name'      => $entry['name'],
                'year'      => $entry['year'],
                'character' => $entry['character'],
                'episodes'  => $entry['episodes'],
                'poster'    => $entry['poster'] === null ? null : "/people/{$personId}/poster/{$entry['poster']}",
                'url'       => $url,
                'titleId'   => $url === null ? null : $entry['titleId'],
            ];
        }

        $ordered = [];

        foreach (['actor', 'director', 'writer'] as $role) {
            foreach (['movie', 'show'] as $kind) {
                if (isset($groups["{$role}:{$kind}"])) {
                    $ordered[] = ['role' => $role, 'kind' => $kind, 'entries' => $groups["{$role}:{$kind}"]];
                }
            }
        }

        return $ordered;
    }
}
