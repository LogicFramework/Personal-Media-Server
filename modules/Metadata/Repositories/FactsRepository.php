<?php

declare(strict_types=1);

namespace Modules\Metadata\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;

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
     * @param list<int> $titleIds
     *
     * @return array<int, string> genres any of these titles has, by genre id, by name
     */
    public function genresAmong(array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        $rows = $this->rows(
            'SELECT g.id, g.name FROM ' . $this->table('genres') . ' AS g
             WHERE EXISTS (SELECT 1 FROM ' . $this->table('title_genres') . ' AS t
                           WHERE t.genre_id = g.id AND t.title_id = ANY (?::bigint[]))
             ORDER BY g.name, g.id',
            ['{' . implode(',', array_map('intval', $titleIds)) . '}'],
        );

        return array_column($rows, 'name', 'id');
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
     * @return list<array{name: string, role: string, character_name: string|null}> in credit order
     */
    public function creditsOf(int $titleId): array
    {
        return $this->rows(
            'SELECT p.name, c.role, c.character_name FROM ' . $this->table('credits') . ' AS c
             JOIN ' . $this->table('people') . ' AS p ON p.id = c.person_id
             WHERE c.title_id = ? ORDER BY c.position, c.id',
            [$titleId],
        );
    }

    /**
     * Actors whose name is meant, closest first, with the titles they act in.
     *
     * @return list<array{name: string, titles: list<int>}>
     */
    public function actors(string $text, int $limit): array
    {
        $this->rows("SELECT set_config('pg_trgm.word_similarity_threshold', ?, false)", [self::SIMILARITY]);

        $part  = '%' . addcslashes($text, '\\%_') . '%';
        $match = 'public.pms_fold(p.name) LIKE public.pms_fold(?)';
        $binds = [$part];

        if (mb_strlen($text) >= self::FUZZY_FROM) {
            $match .= ' OR public.pms_fold(?) OPERATOR(public.<%) public.pms_fold(p.name)';
            $binds[] = $text;
        }

        $rows = $this->rows(
            'SELECT p.name, string_agg(DISTINCT c.title_id::text, \',\') AS titles
             FROM ' . $this->table('people') . ' AS p
             JOIN ' . $this->table('credits') . " AS c ON c.person_id = p.id AND c.role = 'actor'
             WHERE {$match}
             GROUP BY p.id, p.name
             ORDER BY (public.pms_fold(p.name) LIKE public.pms_fold(?)) DESC,
                 public.word_similarity(public.pms_fold(?), public.pms_fold(p.name)) DESC, p.name, p.id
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
