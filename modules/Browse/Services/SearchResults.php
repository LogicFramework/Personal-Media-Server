<?php

declare(strict_types=1);

namespace Modules\Browse\Services;

use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\Catalog;
use Modules\Catalog\Services\CatalogBrowser;
use Modules\Catalog\Services\CatalogCollections;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
use Modules\Library\Services\Actor;
use Modules\Metadata\Services\TitleFacts;

/**
 * Search results grouped as the page shows them: movies, shows, episodes and
 * people (BRW-01, BRW-02).
 */
class SearchResults
{
    public const MIN_TEXT = 2;

    private const TITLES = 24;

    private const EPISODES = 20;

    private const PEOPLE = 10;

    private const TITLES_PER_PERSON = 12;

    /** Names looked at before those without a visible title are left out. */
    private const NAMES = 100;

    public function __construct(
        private readonly CatalogBrowser $browser,
        private readonly Catalog $catalog,
        private readonly TitleFacts $facts,
        private readonly Cards $cards,
        private readonly CatalogCollections $collections,
        private readonly CollectionCards $collectionCards,
    ) {
    }

    /**
     * @return array{collections: list<CollectionCard>, movies: list<Card>, shows: list<Card>, episodes: list<array{episode: Title, show: Title}>, people: list<array{name: string, titles: list<Title>}>}
     */
    public function find(Actor $actor, int $profileId, string $text): array
    {
        $hits     = $this->browser->search($actor, $text, self::TITLES, self::EPISODES);
        $contexts = $this->catalog->contexts($actor, array_map(static fn (array $hit): int => $hit['episode']->id, $hits->episodes));
        $episodes = [];

        foreach ($hits->episodes as ['episode' => $episode]) {
            if (isset($contexts[$episode->id])) {
                $episodes[] = ['episode' => $episode, 'show' => $contexts[$episode->id]->top];
            }
        }

        return [
            'collections' => $this->collectionCards->of($profileId, $this->collections->search($actor, $text, self::TITLES)),
            'movies'   => $this->cards->of($actor, $profileId, $hits->movies),
            'shows'    => $this->cards->of($actor, $profileId, $hits->shows),
            'episodes' => $episodes,
            'people'   => $this->people($actor, $text),
        ];
    }

    /**
     * @return list<array{name: string, titles: list<Title>}>
     */
    private function people(Actor $actor, string $text): array
    {
        $actors = $this->facts->actors($text, self::NAMES);

        if ($actors === []) {
            return [];
        }

        $ids     = array_values(array_unique(array_merge(...array_column($actors, 'titles'))));
        $visible = [];

        // Only what the account may see and has a file: the same as the lists.
        foreach ($this->browser->first($actor, new BrowseQuery([TitleKind::Movie, TitleKind::Show], onlyIds: $ids), count($ids)) as $title) {
            $visible[$title->id] = $title;
        }

        $people = [];

        foreach ($actors as $person) {
            $titles = [];

            foreach ($visible as $id => $title) {
                if (in_array($id, $person['titles'], true)) {
                    $titles[] = $title;
                }
            }

            if ($titles !== []) {
                $people[] = ['name' => $person['name'], 'titles' => array_slice($titles, 0, self::TITLES_PER_PERSON)];
            }

            if (count($people) === self::PEOPLE) {
                break;
            }
        }

        return $people;
    }
}
