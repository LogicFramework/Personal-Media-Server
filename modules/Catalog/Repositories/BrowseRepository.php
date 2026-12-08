<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKey;
use Modules\Catalog\Services\TitleKind;

/**
 * Lists and search over the titles table. Every method is limited to the
 * libraries it is given.
 */
class BrowseRepository
{
    /** From this many characters on a name may differ by typos. */
    private const FUZZY_FROM = 4;

    /** pg_trgm's word similarity from which a name counts as meant. */
    private const SIMILARITY = '0.4';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @param list<int> $libraryIds
     */
    public function count(BrowseQuery $query, array $libraryIds): int
    {
        if ($libraryIds === []) {
            return 0;
        }

        [$where, $binds] = $this->where($query, $libraryIds);

        return (int) $this->rows('SELECT count(*) AS n FROM ' . $this->table('titles') . " AS t WHERE {$where}", $binds)[0]['n'];
    }

    /**
     * @param list<int> $libraryIds
     *
     * @return list<Title>
     */
    public function page(BrowseQuery $query, array $libraryIds, int $limit, int $offset): array
    {
        if ($libraryIds === []) {
            return [];
        }

        [$where, $binds]       = $this->where($query, $libraryIds);
        [$join, $order, $more] = $this->order($query);

        return $this->titles(
            'SELECT t.* FROM ' . $this->table('titles') . " AS t {$join} WHERE {$where} ORDER BY {$order} LIMIT ? OFFSET ?",
            [...$more, ...$binds, $limit, $offset],
        );
    }

    /**
     * @param list<int> $libraryIds
     *
     * @return list<int> ids of every match, in random order
     */
    public function shuffled(BrowseQuery $query, array $libraryIds): array
    {
        if ($libraryIds === []) {
            return [];
        }

        [$where, $binds] = $this->where($query, $libraryIds);

        return $this->ids('SELECT t.id FROM ' . $this->table('titles') . " AS t WHERE {$where} ORDER BY random()", $binds);
    }

    /**
     * @param list<TitleKind> $kinds
     * @param list<int>       $libraryIds
     *
     * @return list<int>
     */
    public function allIds(array $kinds, array $libraryIds): array
    {
        if ($libraryIds === []) {
            return [];
        }

        [$where, $binds] = $this->where(new BrowseQuery($kinds), $libraryIds);

        return $this->ids('SELECT t.id FROM ' . $this->table('titles') . " AS t WHERE {$where}", $binds);
    }

    /**
     * @param list<int> $libraryIds
     *
     * @return list<int> the years there is something of, newest first
     */
    public function years(TitleKind $kind, array $libraryIds): array
    {
        if ($libraryIds === []) {
            return [];
        }

        [$where, $binds] = $this->where(new BrowseQuery([$kind]), $libraryIds);

        return array_map('intval', array_column($this->rows(
            'SELECT DISTINCT ' . $this->year('t') . ' AS y FROM ' . $this->table('titles') . " AS t
             WHERE {$where} AND " . $this->year('t') . ' IS NOT NULL ORDER BY y DESC',
            $binds,
        ), 'y'));
    }

    /**
     * Movies or shows whose name or original name is meant, closest first.
     *
     * @param list<int> $libraryIds
     * @param string    $key        the searched text, reduced like TitleKey::of()
     *
     * @return list<Title>
     */
    public function search(TitleKind $kind, array $libraryIds, string $key, int $limit): array
    {
        if ($libraryIds === [] || $key === '') {
            return [];
        }

        $this->tolerateTypos();
        [$where, $binds] = $this->where(new BrowseQuery([$kind], text: $key), $libraryIds);
        [$rank, $more]   = $this->relevance('t', $key);

        return $this->titles(
            'SELECT t.* FROM ' . $this->table('titles') . " AS t WHERE {$where} ORDER BY {$rank}, t.sort_name, t.id LIMIT ?",
            [...$binds, ...$more, $limit],
        );
    }

    /**
     * Episodes with a file whose name is meant, closest first.
     *
     * @param list<int> $libraryIds
     *
     * @return list<array{episode: Title, showId: int}>
     */
    public function searchEpisodes(array $libraryIds, string $key, int $limit): array
    {
        if ($libraryIds === [] || $key === '') {
            return [];
        }

        $this->tolerateTypos();
        $titles          = $this->table('titles');
        $files           = $this->table('title_files');
        [$match, $binds] = $this->matches('e', $key);
        [$rank, $more]   = $this->relevance('e', $key);
        $rows            = $this->rows(
            "SELECT e.*, p.id AS show_id FROM {$titles} AS e
             JOIN {$titles} AS s ON s.id = e.parent_id
             JOIN {$titles} AS p ON p.id = s.parent_id
             WHERE e.kind = 'episode' AND e.name <> '' AND p.library_id IN ? AND {$match}
               AND EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = e.id)
             ORDER BY {$rank}, p.sort_name, e.season_number, e.episode_number, e.id LIMIT ?",
            [$libraryIds, ...$binds, ...$more, $limit],
        );

        return array_map(
            static fn (array $row): array => ['episode' => Title::fromRow($row), 'showId' => (int) $row['show_id']],
            $rows,
        );
    }

    /**
     * @param list<int> $libraryIds
     *
     * @return array{string, list<mixed>} the condition on "t" and its binds
     */
    private function where(BrowseQuery $query, array $libraryIds): array
    {
        $kinds = array_map(static fn (TitleKind $kind): string => $kind->value, $query->kinds);
        $where = ['t.kind IN ?', 't.library_id IN ?', $this->playable('t')];
        $binds = [$kinds, $libraryIds];

        if ($query->year !== null) {
            $where[] = $this->year('t') . ' = ?';
            $binds[] = $query->year;
        }

        if ($query->text !== '') {
            $this->tolerateTypos();
            [$match, $more] = $this->matches('t', TitleKey::of($query->text));
            $where[]        = $match;
            array_push($binds, ...$more);
        }

        if ($query->onlyIds !== null) {
            if ($query->onlyIds === []) {
                $where[] = '1 = 0';
            } else {
                $where[] = 't.id IN ?';
                $binds[] = array_map('intval', $query->onlyIds);
            }
        }

        if ($query->exceptIds !== []) {
            $where[] = 't.id NOT IN ?';
            $binds[] = array_map('intval', $query->exceptIds);
        }

        if ($query->genreIds !== null) {
            if ($query->genreIds === []) {
                $where[] = "t.metadata_status = 'matched' AND 1 = 0";
            } else {
                $where[] = "t.metadata_status = 'matched' AND t.id IN ?";
                $binds[] = array_map('intval', $query->genreIds);
            }
        }

        return [implode(' AND ', $where), $binds];
    }

    /**
     * @return array{string, string, list<mixed>} a join, the order and the binds of the join
     */
    private function order(BrowseQuery $query): array
    {
        $down  = $query->reverse ? 'ASC' : 'DESC';
        $up    = $query->reverse ? 'DESC' : 'ASC';
        $names = 't.sort_name, t.year, t.id';

        if ($query->sort === BrowseSort::Ranked && Dialect::of($this->db)->isSqlite()) {
            $rows  = $binds = [];

            foreach ($query->ranks as $id => $time) {
                $rows[] = 'SELECT ? AS id, ? AS at';
                array_push($binds, $id, $time);
            }

            // The times are UTC text, which sorts as time.
            $source = $rows === [] ? 'SELECT NULL AS id, NULL AS at WHERE 0' : implode(' UNION ALL ', $rows);

            return ["LEFT JOIN ({$source}) AS r ON r.id = t.id", "r.at {$down} NULLS LAST, {$names}", $binds];
        }

        if ($query->sort === BrowseSort::Ranked) {
            $ids   = array_keys($query->ranks);
            $times = '{' . implode(',', array_map(static fn (string $time): string => '"' . preg_replace('/[^0-9TZ:+. -]/', '', $time) . '"', $query->ranks)) . '}';

            return [
                'LEFT JOIN unnest(?::bigint[], ?::timestamptz[]) AS r (id, at) ON r.id = t.id',
                "r.at {$down} NULLS LAST, {$names}",
                [$this->numbers($ids), $times],
            ];
        }

        return ['', match ($query->sort) {
            BrowseSort::Name   => "t.sort_name {$up}, t.year {$up}, t.id {$up}",
            BrowseSort::Year   => $this->year('t') . " {$down} NULLS LAST, {$names}",
            BrowseSort::Added  => $this->added('t') . " {$down}, t.id {$down}",
            BrowseSort::Rating => "t.rating {$down} NULLS LAST, {$names}",
        }, []];
    }

    /** SQL telling whether a movie or show has a file. */
    private function playable(string $alias): string
    {
        $files  = $this->table('title_files');
        $titles = $this->table('titles');

        return "CASE WHEN {$alias}.kind = 'show'
            THEN EXISTS (SELECT 1 FROM {$titles} AS s
                     JOIN {$titles} AS e ON e.parent_id = s.id
                     JOIN {$files} AS f ON f.title_id = e.id
                     WHERE s.parent_id = {$alias}.id)
            ELSE EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = {$alias}.id)
        END";
    }

    private function year(string $alias): string
    {
        return "COALESCE({$alias}.year, " . Dialect::of($this->db)->yearOf("{$alias}.release_date") . ')';
    }

    private function added(string $alias): string
    {
        $titles = $this->table('titles');
        $files  = $this->table('title_files');

        return "CASE WHEN {$alias}.kind = 'show'
            THEN (SELECT max(e.added_at) FROM {$titles} AS s
                  JOIN {$titles} AS e ON e.parent_id = s.id
                  WHERE s.parent_id = {$alias}.id
                    AND EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = e.id))
            ELSE {$alias}.added_at
        END";
    }

    /**
     * Part of the name or original name; longer texts also with typos. The
     * expressions are the indexed ones.
     *
     * @return array{string, list<string>}
     */
    private function matches(string $alias, string $key): array
    {
        $part  = (mb_strlen($key) < 2 ? '' : '%') . $this->escaped($key) . '%';
        $sql   = Dialect::of($this->db);
        $names = [$sql->fold("{$alias}.search_name"), $sql->fold("{$alias}.original_name")];
        $any   = $binds = [];

        foreach ($names as $name) {
            $any[]   = $sql->like($name, $sql->fold('?'));
            $binds[] = $part;

            if (mb_strlen($key) >= self::FUZZY_FROM) {
                $any[]   = $sql->typo('?', $name, self::SIMILARITY);
                $binds[] = $key;
            }
        }

        return ['(' . implode(' OR ', $any) . ')', $binds];
    }

    /**
     * Equal names first, then those beginning with the text, then those holding
     * it, then the most similar.
     *
     * @return array{string, list<string>}
     */
    private function relevance(string $alias, string $key): array
    {
        $sql   = Dialect::of($this->db);
        $names = [$sql->fold("{$alias}.search_name"), $sql->fold("{$alias}.original_name")];
        $ranks = $closeness = $first = $second = [];

        foreach ($names as $name) {
            $ranks[] = "CASE WHEN {$name} = {$sql->fold('?')} THEN 3
                WHEN {$sql->like($name, $sql->fold('?'))} THEN 2
                WHEN {$sql->like($name, $sql->fold('?'))} THEN 1 ELSE 0 END";
            array_push($first, $key, $this->escaped($key) . '%', '%' . $this->escaped($key) . '%');
            $closeness[] = "COALESCE({$sql->closeness($sql->fold('?'), $name)}, 0)";
            $second[]    = $key;
        }

        return [
            $sql->greatest($ranks) . ' DESC, ' . $sql->greatest($closeness) . ' DESC',
            [...$first, ...$second],
        ];
    }

    private function tolerateTypos(): void
    {
        Dialect::of($this->db)->typoThreshold($this->db, self::SIMILARITY);
    }

    private function escaped(string $text): string
    {
        return addcslashes($text, '\\%_');
    }

    /**
     * @param list<int> $ids
     */
    private function numbers(array $ids): string
    {
        return '{' . implode(',', array_map('intval', $ids)) . '}';
    }

    private function table(string $name): string
    {
        return $this->db->prefixTable($name);
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<Title>
     */
    private function titles(string $sql, array $binds): array
    {
        return array_map(Title::fromRow(...), $this->rows($sql, $binds));
    }

    /**
     * @param list<mixed> $binds
     *
     * @return list<int>
     */
    private function ids(string $sql, array $binds): array
    {
        return array_map('intval', array_column($this->rows($sql, $binds), 'id'));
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
            throw new DatabaseException('Catalog query failed.');
        }

        return $result->getResultArray();
    }
}
