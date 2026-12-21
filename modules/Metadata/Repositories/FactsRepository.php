<?php

declare(strict_types=1);

namespace Modules\Metadata\Repositories;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\TitleSubquery;

/**
 * What the pages and the search read from genres, people and credits.
 */
class FactsRepository
{
    /** pg_trgm's word similarity from which a name counts as meant. */
    private const SIMILARITY = '0.4';

    private const FUZZY_FROM = 4;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return array<int, string> genres any of these titles has, by genre id, by name
     */
    public function genresAmong(TitleSubquery $titles): array
    {
        $rows = $this->rows(
            'SELECT g.id, g.name FROM ' . $this->table('genres') . ' AS g
             WHERE EXISTS (SELECT 1 FROM ' . $this->table('title_genres') . ' AS t
                           WHERE t.genre_id = g.id AND t.title_id IN (' . $titles->sql . '))
             ORDER BY g.name, g.id',
            $titles->binds,
        );

        return array_column($rows, 'name', 'id');
    }

    /**
     * @return array<int, array{name: string, count: int}> genres of these titles by genre id, with
     *                                                      how many of the titles have each
     */
    public function genreSizes(TitleSubquery $titles): array
    {
        $rows = $this->rows(
            'SELECT g.id, g.name, COUNT(DISTINCT t.title_id) AS n FROM ' . $this->table('title_genres') . ' AS t
             JOIN ' . $this->table('genres') . ' AS g ON g.id = t.genre_id
             WHERE t.title_id IN (' . $titles->sql . ')
             GROUP BY g.id, g.name',
            $titles->binds,
        );
        $sizes = [];

        foreach ($rows as $row) {
            $sizes[(int) $row['id']] = ['name' => (string) $row['name'], 'count' => (int) $row['n']];
        }

        return $sizes;
    }

    /**
     * @return list<int>
     */
    public function titlesWithGenre(int $genreId): array
    {
        return array_map('intval', array_column(
            $this->rows('SELECT title_id FROM ' . $this->table('title_genres') . ' WHERE genre_id = ?', [$genreId]),
            'title_id',
        ));
    }

    /**
     * @return array<int, string> the genres of one title by genre id, by name
     */
    public function genresOf(int $titleId): array
    {
        $rows = $this->rows(
            'SELECT g.id, g.name FROM ' . $this->table('title_genres') . ' AS t
             JOIN ' . $this->table('genres') . ' AS g ON g.id = t.genre_id
             WHERE t.title_id = ? ORDER BY g.name, g.id',
            [$titleId],
        );

        return array_column($rows, 'name', 'id');
    }

    /**
     * @return list<array{person_id: int|string, name: string, role: string, character_name: string|null}> in credit order
     */
    public function creditsOf(int $titleId): array
    {
        return $this->rows(
            'SELECT p.id AS person_id, p.name, c.role, c.character_name FROM ' . $this->table('credits') . ' AS c
             JOIN ' . $this->table('people') . ' AS p ON p.id = c.person_id
             WHERE c.title_id = ? ORDER BY c.position, c.id',
            [$titleId],
        );
    }

    /**
     * @return array<string, string|null>|null what MetadataRepository::saveExtras() kept of a title
     */
    public function extrasOf(int $titleId): ?array
    {
        return $this->rows('SELECT * FROM ' . $this->table('title_extras') . ' WHERE title_id = ?', [$titleId])[0] ?? null;
    }

    /**
     * @return array<int, string> the IMDb number TMDB gave each movie and show that has one, by title id
     */
    public function imdbIds(): array
    {
        $ids = [];

        foreach ($this->rows('SELECT title_id, imdb_id FROM ' . $this->table('title_extras') . ' WHERE imdb_id IS NOT NULL', []) as $row) {
            $ids[(int) $row['title_id']] = (string) $row['imdb_id'];
        }

        return $ids;
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, array{name: string|null, overview: string|null, tagline: string|null}> the texts in one language, by title id
     */
    public function translationsOf(array $titleIds, string $locale): array
    {
        if ($titleIds === []) {
            return [];
        }

        $found = [];

        foreach ($this->rows('SELECT * FROM ' . $this->table('title_translations') . ' WHERE locale = ? AND title_id IN ?', [$locale, $titleIds]) as $row) {
            $found[(int) $row['title_id']] = ['name' => $row['name'], 'overview' => $row['overview'], 'tagline' => $row['tagline']];
        }

        return $found;
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, list<string>> the genres of each of these titles that has any, by title id
     */
    public function genresOfTitles(array $titleIds): array
    {
        $found = [];

        if ($titleIds !== []) {
            foreach (
                $this->rows(
                    'SELECT t.title_id, g.name FROM ' . $this->table('title_genres') . ' AS t
                 JOIN ' . $this->table('genres') . ' AS g ON g.id = t.genre_id WHERE t.title_id IN ? ORDER BY g.name',
                    [$titleIds],
                ) as $row
            ) {
                $found[(int) $row['title_id']][] = (string) $row['name'];
            }
        }

        return $found;
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, string> the original language (ISO 639-1) of each of these titles that has one, by title id
     */
    public function languagesOfTitles(array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        return array_column($this->rows(
            'SELECT title_id, original_language FROM ' . $this->table('title_extras') . ' WHERE original_language IS NOT NULL AND title_id IN ?',
            [$titleIds],
        ), 'original_language', 'title_id');
    }

    /**
     * @param list<int> $titleIds
     *
     * @return list<array{title_id: int|string, tmdb_id: int|string}> TMDB genre ids of these titles
     */
    public function genreRecordsOf(array $titleIds): array
    {
        return $titleIds === [] ? [] : $this->rows(
            'SELECT t.title_id, g.tmdb_id FROM ' . $this->table('title_genres') . ' AS t JOIN ' . $this->table('genres') . ' AS g ON g.id = t.genre_id WHERE t.title_id IN ?',
            [$titleIds],
        );
    }

    /**
     * @param list<int> $titleIds
     *
     * @return list<array{title_id: int|string, tmdb_id: int|string, role: string, position: int|string|null}> in credit order
     */
    public function creditRecordsOf(array $titleIds): array
    {
        return $titleIds === [] ? [] : $this->rows(
            'SELECT c.title_id, p.tmdb_id, c.role, c.position FROM ' . $this->table('credits') . ' AS c
             JOIN ' . $this->table('people') . ' AS p ON p.id = c.person_id WHERE c.title_id IN ? ORDER BY c.title_id, c.position, c.id',
            [$titleIds],
        );
    }

    /**
     * @param list<int> $titleIds
     *
     * @return list<array{title_id: int|string, tmdb_id: int|string}> what TMDB recommends beside these titles, the closest first
     */
    public function recommendationsOfTitles(array $titleIds): array
    {
        return $titleIds === [] ? [] : $this->rows(
            'SELECT title_id, tmdb_id FROM ' . $this->table('title_recommendations') . ' WHERE title_id IN ? ORDER BY title_id, position',
            [$titleIds],
        );
    }

    /**
     * @return list<int> TMDB ids of what TMDB recommends beside a title, the closest first
     */
    public function recommendedOf(int $titleId): array
    {
        return array_map('intval', array_column($this->rows(
            'SELECT tmdb_id FROM ' . $this->table('title_recommendations') . ' WHERE title_id = ? ORDER BY position',
            [$titleId],
        ), 'tmdb_id'));
    }

    /**
     * @return array<string, int> how many of these titles were made in each language, by ISO 639-1 code, most first
     */
    public function languagesAmong(TitleSubquery $titles): array
    {
        $rows = $this->rows(
            'SELECT x.original_language AS language, COUNT(*) AS n FROM ' . $this->table('title_extras') . ' AS x
             WHERE x.original_language IS NOT NULL AND x.title_id IN (' . $titles->sql . ')
             GROUP BY x.original_language ORDER BY n DESC, x.original_language',
            $titles->binds,
        );

        return array_map('intval', array_column($rows, 'n', 'language'));
    }

    /**
     * @return list<int> titles made in this language; whether that is current is the caller's filter
     */
    public function titlesInLanguage(string $language): array
    {
        return array_map('intval', array_column(
            $this->rows('SELECT title_id FROM ' . $this->table('title_extras') . ' WHERE original_language = ?', [$language]),
            'title_id',
        ));
    }

    /**
     * @return array<string, mixed>|null a person as stored
     */
    public function person(int $personId): ?array
    {
        return $this->rows('SELECT * FROM ' . $this->table('people') . ' WHERE id = ?', [$personId])[0] ?? null;
    }

    /**
     * @return list<array{title_id: int, role: string, character_name: string|null}> every credit of a person
     */
    public function creditsOfPerson(int $personId): array
    {
        return array_map(static fn (array $row): array => [
            'title_id'       => (int) $row['title_id'],
            'role'           => (string) $row['role'],
            'character_name' => $row['character_name'],
        ], $this->rows(
            'SELECT title_id, role, character_name FROM ' . $this->table('credits') . ' WHERE person_id = ? ORDER BY position, id',
            [$personId],
        ));
    }

    /**
     * Actors whose name is meant, closest first, with the titles they act in.
     *
     * @return list<array{name: string, titles: list<int>}>
     */
    public function actors(string $text, int $limit, bool $typos = true): array
    {
        $sql = Dialect::of($this->db);

        $part  = '%' . addcslashes($text, '\\%_') . '%';
        $name  = $sql->fold('p.name');
        $match = $sql->like($name, $sql->fold('?'));
        $binds = [$part];

        if ($typos && mb_strlen($text) >= self::FUZZY_FROM) {
            $match .= ' OR ' . $sql->typo('?', $name, self::SIMILARITY);
            $binds[] = $text;
        }

        $titles = 'group_concat(DISTINCT c.title_id)';
        $rows   = $this->rows(
            "SELECT p.name, {$titles} AS titles
             FROM {$this->table('people')} AS p
             JOIN {$this->table('credits')} AS c ON c.person_id = p.id AND c.role = 'actor'
             WHERE {$match}
             GROUP BY p.id, p.name
             ORDER BY ({$sql->like($name, $sql->fold('?'))}) DESC,
                 {$sql->closeness($sql->fold('?'), $name)} DESC, p.name, p.id
             LIMIT ?",
            [...$binds, $part, $text, $limit],
        );

        return array_map(static fn (array $row): array => [
            'name'   => $row['name'],
            'titles' => array_map('intval', explode(',', $row['titles'])),
        ], $rows);
    }

    private function table(string $name): string
    {
        return $this->db->prefixTable($name);
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $binds): array
    {
        $result = $this->db->query($sql, $binds);

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if (! is_object($result)) {
            throw new DatabaseException('Metadata query failed.');
        }

        return $result->getResultArray();
    }
}
