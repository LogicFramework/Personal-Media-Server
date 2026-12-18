<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\BrowseQuery;
use Modules\Catalog\Services\BrowseSort;
use Modules\Catalog\Services\StreamFilter;
use Modules\Catalog\Support\Scope;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKey;
use Modules\Catalog\Services\TitleKind;
use Modules\Catalog\Services\TitleSubquery;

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
     * The matches whose metadata is current, as a statement to place in another.
     *
     * @param list<int> $libraryIds at least one
     */
    public function matchedIds(BrowseQuery $query, array $libraryIds): TitleSubquery
    {
        [$where, $binds] = $this->where($query, $libraryIds);

        return new TitleSubquery(
            'SELECT t.id FROM ' . $this->table('titles') . " AS t WHERE {$where} AND t.metadata_status = 'matched'",
            $binds,
        );
    }

    /**
     * What the present files of a kind hold, to filter by (BRW-05).
     *
     * @param list<int> $libraryIds
     *
     * @return array{resolutions: list<string>, audio: list<string>, subtitles: list<string>}
     *               resolutions as keys of StreamFilter::RESOLUTIONS, best first
     */
    public function streamChoices(TitleKind $kind, array $libraryIds): array
    {
        if ($libraryIds === []) {
            return ['resolutions' => [], 'audio' => [], 'subtitles' => []];
        }

        $titles = $this->table('titles');
        $links  = $this->table('title_files');
        $binds  = [$kind->value];
        $scope  = Scope::condition('t', $libraryIds, $binds);
        $join   = $kind === TitleKind::Show
            ? "JOIN {$titles} AS s ON s.parent_id = t.id JOIN {$titles} AS e ON e.parent_id = s.id JOIN {$links} AS tf ON tf.title_id = e.id"
            : "JOIN {$links} AS tf ON tf.title_id = t.id";
        $files = "SELECT m.id FROM {$titles} AS t {$join}
            JOIN {$this->table('media_files')} AS m ON m.id = tf.media_file_id
            WHERE t.kind = ? AND {$scope} AND m.status = 'present'";
        $streams = $this->table('media_streams');
        $values  = fn (string $sql): array => array_column($this->rows($sql, $binds), 'v');

        $found = $values(
            'SELECT DISTINCT ' . $this->pictureClass('p') . " AS v FROM {$streams} AS p
             WHERE p.kind = 'video' AND p.height > 0 AND p.stream_index = {$this->firstPicture('p')}
               AND p.media_file_id IN ({$files})",
        );

        return [
            'resolutions' => array_values(array_intersect(array_keys(StreamFilter::RESOLUTIONS), $found)),
            'audio'       => $values(
                "SELECT DISTINCT a.language AS v FROM {$streams} AS a
                 WHERE a.kind = 'audio' AND a.language <> '' AND a.media_file_id IN ({$files}) ORDER BY v",
            ),
            'subtitles' => $values(
                'SELECT DISTINCT ' . $this->baseLanguage('u.language') . " AS v FROM {$this->table('subtitles')} AS u
                 WHERE u.language <> '' AND u.media_file_id IN ({$files}) ORDER BY v",
            ),
        ];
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
    public function search(TitleKind $kind, array $libraryIds, string $key, int $limit, bool $typos = true): array
    {
        if ($libraryIds === [] || $key === '') {
            return [];
        }

        [$where, $binds] = $this->where(new BrowseQuery([$kind], text: $key), $libraryIds, $typos);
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
    public function searchEpisodes(array $libraryIds, string $key, int $limit, bool $typos = true): array
    {
        if ($libraryIds === [] || $key === '') {
            return [];
        }

        $titles          = $this->table('titles');
        $files           = $this->table('title_files');
        [$match, $binds] = $this->matches('e', $key, $typos);
        [$rank, $more]   = $this->relevance('e', $key);
        $scopeBinds      = [];
        $scope           = Scope::condition('p', $libraryIds, $scopeBinds);
        $rows            = $this->rows(
            "SELECT e.*, p.id AS show_id FROM {$titles} AS e
             JOIN {$titles} AS s ON s.id = e.parent_id
             JOIN {$titles} AS p ON p.id = s.parent_id
             WHERE e.kind = 'episode' AND e.name <> '' AND {$scope} AND {$match}
               AND EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = e.id)
             ORDER BY {$rank}, p.sort_name, e.season_number, e.episode_number, e.id LIMIT ?",
            [...$scopeBinds, ...$binds, ...$more, $limit],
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
    private function where(BrowseQuery $query, array $libraryIds, bool $typos = true): array
    {
        $kinds = array_map(static fn (TitleKind $kind): string => $kind->value, $query->kinds);
        $binds = [$kinds];
        $where = ['t.kind IN ?', Scope::condition('t', $libraryIds, $binds), $this->playable('t')];

        if ($query->year !== null) {
            $where[] = $this->year('t') . ' = ?';
            $binds[] = $query->year;
        }

        if ($query->text !== '') {
            [$match, $more] = $this->matches('t', TitleKey::of($query->text), $typos);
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

        if (! $query->streams->isEmpty()) {
            [$holds, $more] = $this->holds('t', $query->streams);
            $where[]        = $holds;
            array_push($binds, ...$more);
        }

        return [implode(' AND ', $where), $binds];
    }

    /**
     * SQL telling whether one present file of a movie, or of an episode of a
     * show, holds everything the filter asks for. The inner lists do not depend
     * on the title, so each is worked out once.
     *
     * @return array{string, list<string>}
     */
    private function holds(string $alias, StreamFilter $filter): array
    {
        $streams = $this->table('media_streams');
        $where   = ["m.status = 'present'"];
        $binds   = [];

        if ($filter->resolution !== null) {
            $where[] = "m.id IN (SELECT p.media_file_id FROM {$streams} AS p
                WHERE p.kind = 'video' AND p.height > 0 AND p.stream_index = {$this->firstPicture('p')}
                  AND {$this->pictureClass('p')} = ?)";
            $binds[] = $filter->resolution;
        }

        if ($filter->audioLanguage !== null) {
            $where[] = "m.id IN (SELECT a.media_file_id FROM {$streams} AS a WHERE a.kind = 'audio' AND a.language = ?)";
            $binds[] = $filter->audioLanguage;
        }

        if ($filter->subtitleLanguage !== null) {
            $where[] = "m.id IN (SELECT u.media_file_id FROM {$this->table('subtitles')} AS u
                WHERE {$this->baseLanguage('u.language')} = ?)";
            $binds[] = $filter->subtitleLanguage;
        }

        $titles = $this->table('titles');
        $files  = $this->table('title_files') . ' AS tf JOIN ' . $this->table('media_files') . ' AS m ON m.id = tf.media_file_id';
        $where  = implode(' AND ', $where);
        $sql    = "CASE WHEN {$alias}.kind = 'show'
            THEN EXISTS (SELECT 1 FROM {$titles} AS s
                     JOIN {$titles} AS e ON e.parent_id = s.id
                     JOIN {$this->table('title_files')} AS tf ON tf.title_id = e.id
                     JOIN {$this->table('media_files')} AS m ON m.id = tf.media_file_id
                     WHERE s.parent_id = {$alias}.id AND {$where})
            ELSE EXISTS (SELECT 1 FROM {$files} WHERE tf.title_id = {$alias}.id AND {$where})
        END";

        return [$sql, [...$binds, ...$binds]];
    }

    /** The stream that is the picture of its file; later ones are covers and the like. */
    private function firstPicture(string $alias): string
    {
        return '(SELECT min(f.stream_index) FROM ' . $this->table('media_streams') . " AS f
            WHERE f.media_file_id = {$alias}.media_file_id AND f.kind = 'video')";
    }

    /** The classes of FileMatching::resolutions(): by width too, as a wide picture is less tall than its class. */
    private function pictureClass(string $alias): string
    {
        return "CASE WHEN {$alias}.width >= 3800 OR {$alias}.height >= 2100 THEN '4k'
            WHEN {$alias}.width >= 1900 OR {$alias}.height >= 1060 THEN '1080p'
            WHEN {$alias}.width >= 1260 OR {$alias}.height >= 700 THEN '720p'
            ELSE 'sd' END";
    }

    /** "pt-BR" of a downloaded subtitle is "pt". */
    private function baseLanguage(string $column): string
    {
        return "lower(CASE WHEN instr({$column}, '-') > 0 THEN substr({$column}, 1, instr({$column}, '-') - 1) ELSE {$column} END)";
    }

    /**
     * @return array{string, string, list<mixed>} a join, the order and the binds of the join
     */
    private function order(BrowseQuery $query): array
    {
        $down  = $query->reverse ? 'ASC' : 'DESC';
        $up    = $query->reverse ? 'DESC' : 'ASC';
        $names = 't.sort_name, t.year, t.id';

        if ($query->sort === BrowseSort::Ranked) {
            // One value however many titles there are: SQLite limits the terms of
            // a compound SELECT to 500. The times are UTC text, which sorts as time.
            return [
                'LEFT JOIN (SELECT CAST(key AS INTEGER) AS id, value AS at FROM json_each(?)) AS r ON r.id = t.id',
                "r.at {$down} NULLS LAST, {$names}",
                [json_encode((object) $query->ranks, JSON_THROW_ON_ERROR)],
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
        $media  = $this->table('media_files');

        // A file deleted from the disk is only marked missing (rule 7): the title is kept, with its
        // watch data, but not listed until a file of it is present again.
        return "CASE WHEN {$alias}.kind = 'show'
            THEN EXISTS (SELECT 1 FROM {$titles} AS s
                     JOIN {$titles} AS e ON e.parent_id = s.id
                     JOIN {$files} AS f ON f.title_id = e.id
                     JOIN {$media} AS m ON m.id = f.media_file_id AND m.status = 'present'
                     WHERE s.parent_id = {$alias}.id)
            ELSE EXISTS (SELECT 1 FROM {$files} AS f
                     JOIN {$media} AS m ON m.id = f.media_file_id AND m.status = 'present'
                     WHERE f.title_id = {$alias}.id)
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
    private function matches(string $alias, string $key, bool $typos): array
    {
        $part  = (mb_strlen($key) < 2 ? '' : '%') . $this->escaped($key) . '%';
        $sql   = Dialect::of($this->db);
        $names = [$sql->fold("{$alias}.search_name"), $sql->fold("{$alias}.original_name")];
        $any   = $binds = [];

        foreach ($names as $name) {
            $any[]   = $sql->like($name, $sql->fold('?'));
            $binds[] = $part;

            if ($typos && mb_strlen($key) >= self::FUZZY_FROM) {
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

    private function escaped(string $text): string
    {
        return addcslashes($text, '\\%_');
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
