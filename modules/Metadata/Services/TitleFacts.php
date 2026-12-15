<?php

declare(strict_types=1);

namespace Modules\Metadata\Services;

use Modules\Catalog\Services\CatalogMetadata;
use Modules\Catalog\Services\TitleSubquery;
use Modules\Metadata\Repositories\FactsRepository;

/**
 * Genres and people for the pages and the search. Only titles whose metadata is
 * current have any, so a renamed title never shows old facts. It trusts its
 * caller: which titles may be seen is decided by the catalog.
 */
class TitleFacts
{
    private const MAX_SEARCH = 100;

    public function __construct(
        private readonly CatalogMetadata $catalog,
        private readonly FactsRepository $facts,
    ) {
    }

    /**
     * @param TitleSubquery|null $titles the catalog's statement of titles with current metadata; null for none
     *
     * @return array<int, string> genres found among these titles, by genre id, by name
     */
    public function genresAmong(?TitleSubquery $titles): array
    {
        return $titles === null ? [] : $this->facts->genresAmong($titles);
    }

    /**
     * @param TitleSubquery|null $titles the catalog's statement of titles with current metadata; null for none
     *
     * @return array<int, array{name: string, count: int}> by genre id: how many of these titles have it
     */
    public function genreSizes(?TitleSubquery $titles): array
    {
        return $titles === null ? [] : $this->facts->genreSizes($titles);
    }

    /**
     * @return list<int> titles that were given the genre; whether that is current is the caller's filter
     */
    public function titlesWithGenre(int $genreId): array
    {
        return $this->facts->titlesWithGenre($genreId);
    }

    /**
     * @return array<int, string> by genre id
     */
    public function genresOf(int $titleId): array
    {
        return $this->catalog->matched([$titleId]) === [] ? [] : $this->facts->genresOf($titleId);
    }

    /**
     * @return array{actors: list<array{name: string, character: string|null}>, directors: list<string>}
     */
    public function creditsOf(int $titleId): array
    {
        $credits = ['actors' => [], 'directors' => []];

        foreach ($this->catalog->matched([$titleId]) === [] ? [] : $this->facts->creditsOf($titleId) as $row) {
            if ($row['role'] === 'actor') {
                $credits['actors'][] = ['name' => $row['name'], 'character' => $row['character_name']];
            } elseif ($row['role'] === 'director') {
                $credits['directors'][] = $row['name'];
            }
        }

        return $credits;
    }

    /**
     * Actors meant by a typed name (BRW-02), with the titles whose metadata
     * names them.
     *
     * @return list<array{name: string, titles: list<int>}> closest first
     */
    public function actors(string $text, int $limit, bool $typos = true): array
    {
        $text = trim(mb_substr(str_replace("\0", '', mb_scrub($text, 'UTF-8')), 0, self::MAX_SEARCH));

        if (mb_strlen($text) < 2) {
            return [];
        }

        $found = $this->facts->actors($text, $limit, $typos);
        $ids   = $found === [] ? [] : $this->catalog->matched(array_values(array_unique(array_merge(...array_column($found, 'titles')))));
        $ids   = array_flip($ids);

        return array_values(array_filter(array_map(static fn (array $actor): array => [
            'name'   => $actor['name'],
            'titles' => array_values(array_filter($actor['titles'], static fn (int $id): bool => isset($ids[$id]))),
        ], $found), static fn (array $actor): bool => $actor['titles'] !== []));
    }
}
