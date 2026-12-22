<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Support\Scope;
use Modules\Catalog\Services\TitleKind;
use Modules\Catalog\Services\TitleSubquery;
use Throwable;

/**
 * The titles and title_files tables.
 */
class TitleRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Runs the work in one transaction; any exception rolls all of it back.
     *
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        $this->db->transException(true)->transBegin();

        try {
            $result = $work();
            $this->db->transCommit();

            return $result;
        } catch (Throwable $e) {
            while ($this->db->transDepth > 0 && $this->db->transRollback()) {
                // Once per level of nesting.
            }

            $this->db->resetTransStatus();

            throw $e;
        } finally {
            $this->db->transException(false);
        }
    }

    public function find(int $id): ?Title
    {
        $row = $this->row('SELECT * FROM ' . $this->table('titles') . ' WHERE id = ?', [$id]);

        return $row === null ? null : Title::fromRow($row);
    }

    /**
     * Movies and episodes of a library added at or after a moment, oldest first.
     *
     * @param string $since UTC, `Y-m-d H:i:s`
     *
     * @return list<array{id: int, kind: string, added_at: string}>
     */
    public function addedSince(int $libraryId, string $since): array
    {
        $titles = $this->table('titles');
        $rows   = $this->rows(
            "SELECT t.id, t.kind, t.added_at FROM {$titles} AS t
             WHERE t.kind = 'movie' AND t.library_id = ? AND t.added_at >= ?
             UNION ALL
             SELECT e.id, e.kind, e.added_at FROM {$titles} AS e
             JOIN {$titles} AS s ON s.id = e.parent_id
             JOIN {$titles} AS w ON w.id = s.parent_id
             WHERE e.kind = 'episode' AND w.library_id = ? AND e.added_at >= ?
             ORDER BY 3, 1",
            [$libraryId, $since, $libraryId, $since],
        );

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'added_at' => (string) $r['added_at']], $rows);
    }

    /**
     * Movies, shows, seasons and episodes of these libraries, as a statement to
     * place in another.
     *
     * @param list<int> $libraryIds at least one
     */
    public function idsIn(array $libraryIds): TitleSubquery
    {
        $titles = $this->table('titles');
        $binds  = [];
        $first  = Scope::condition('t', $libraryIds, $binds);
        $second = Scope::condition('t', $libraryIds, $binds);
        $third  = Scope::condition('t', $libraryIds, $binds);

        return new TitleSubquery(
            "SELECT t.id FROM {$titles} AS t WHERE {$first}
             UNION ALL SELECT c.id FROM {$titles} AS t JOIN {$titles} AS c ON c.parent_id = t.id WHERE {$second}
             UNION ALL SELECT g.id FROM {$titles} AS t JOIN {$titles} AS c ON c.parent_id = t.id
                 JOIN {$titles} AS g ON g.parent_id = c.id WHERE {$third}",
            $binds,
        );
    }

    /**
     * The movies and shows that grants of single titles and collections give, in libraries that
     * are enabled.
     *
     * @param list<array{scope: string, id: int}> $scopes
     * @param list<int>|null                      $among  only these movies and shows
     *
     * @return array<int, int> library id by title id
     */
    public function grantedTops(array $scopes, ?array $among = null): array
    {
        $by = ['movie' => [], 'series' => [], 'collection' => []];

        foreach ($scopes as $scope) {
            $by[$scope['scope']][] = $scope['id'];
        }

        if ($by === ['movie' => [], 'series' => [], 'collection' => []] || $among === []) {
            return [];
        }

        $binds = [$by['movie'] ?: [0], $by['series'] ?: [0], $by['collection'] ?: [0]];

        if ($among !== null) {
            $binds[] = $among;
        }

        $rows = $this->rows(
            'SELECT t.id, t.library_id FROM ' . $this->table('titles') . ' AS t
             JOIN ' . $this->table('libraries') . " AS l ON l.id = t.library_id AND l.enabled
             WHERE ((t.kind = 'movie' AND t.id IN ?) OR (t.kind = 'show' AND t.id IN ?) OR (t.kind = 'movie' AND t.collection_id IN ?))"
             . ($among === null ? '' : ' AND t.id IN ?'),
            $binds,
        );

        $tops = [];

        foreach ($rows as $row) {
            $tops[(int) $row['id']] = (int) $row['library_id'];
        }

        return $tops;
    }

    /**
     * @return list<Title> The movies or shows of a library with this recognized name, of any year.
     */
    public function named(int $libraryId, TitleKind $kind, string $key): array
    {
        return $this->titles(
            'SELECT * FROM ' . $this->table('titles') . ' WHERE library_id = ? AND kind = ? AND match_key = ? ORDER BY id',
            [$libraryId, $kind->value, $key],
        );
    }

    /** A new movie or show. */
    public function insert(int $libraryId, TitleKind $kind, string $key, string $name, ?int $year): int
    {
        return (int) $this->row(
            'INSERT INTO ' . $this->table('titles') . ' (kind, library_id, match_key, name, recognized_name,
                 sort_name, search_name, year)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$kind->value, $libraryId, $key, $name, $name, $key, $key, $year],
        )['id'];
    }

    /**
     * The plot an NFO file gives a movie or show (REC-08). It is shown until a source says
     * more, and again when what a source said is forgotten; a plot a person wrote stays (REC-07).
     */
    public function describe(int $id, string $plot): void
    {
        $this->execute(
            'UPDATE ' . $this->table('titles') . " SET recognized_overview = ?,
                 overview = CASE
                     WHEN jsonb_exists(locked_fields, 'overview') THEN overview
                     WHEN overview IS NOT NULL AND overview IS NOT recognized_overview THEN overview
                     ELSE ? END,
                 updated_at = now()
             WHERE id = ?",
            [$plot, $plot, $id],
        );
    }

    /**
     * The content rating an NFO file gives a movie or show (REC-08, PRO-05), or none. It is shown
     * while no source gives one of a known age, and again when what a source said is forgotten; a
     * rating a person set stays (REC-07).
     */
    public function rate(int $id, ?string $label, ?int $age): void
    {
        $shown = "NOT jsonb_exists(locked_fields, 'content_rating')
            AND (rating_recognized = 1
                OR (rating_age IS NULL AND (content_rating IS NULL OR CAST(? AS INTEGER) IS NOT NULL)))";
        $this->execute(
            'UPDATE ' . $this->table('titles') . " SET recognized_rating = ?, recognized_rating_age = ?,
                 content_rating = CASE WHEN {$shown} THEN ? ELSE content_rating END,
                 rating_age = CASE WHEN {$shown} THEN ? ELSE rating_age END,
                 rating_recognized = CASE WHEN {$shown} THEN 1 ELSE rating_recognized END,
                 updated_at = now()
             WHERE id = ?",
            [$label, $age, $age, $label, $age, $age, $age, $id],
        );
    }

    /** A new identity. A name a person wrote stays the one shown (REC-07). */
    public function rename(int $id, string $key, string $name, ?int $year): void
    {
        $kept = "jsonb_exists(locked_fields, 'name')";
        $this->execute(
            'UPDATE ' . $this->table('titles') . " SET match_key = ?, recognized_name = ?,
                 name = CASE WHEN {$kept} THEN name ELSE ? END,
                 sort_name = CASE WHEN {$kept} THEN sort_name ELSE ? END,
                 search_name = CASE WHEN {$kept} THEN search_name ELSE ? END,
                 year = ?, updated_at = now()
             WHERE id = ?",
            [$key, $name, $name, $key, $key, $year, $id],
        );
    }

    /**
     * @return list<Title> The movies or shows of a library shown under this name.
     */
    public function shownAs(int $libraryId, TitleKind $kind, string $key): array
    {
        return $this->titles(
            'SELECT * FROM ' . $this->table('titles') . ' WHERE library_id = ? AND kind = ? AND search_name = ? ORDER BY id',
            [$libraryId, $kind->value, $key],
        );
    }

    /** The movie or show of a library that is this record. */
    public function ofRecord(int $libraryId, TitleKind $kind, int $tmdbId, int $exceptId): ?Title
    {
        $row = $this->row(
            'SELECT * FROM ' . $this->table('titles') . ' WHERE library_id = ? AND kind = ? AND tmdb_id = ? AND id <> ?',
            [$libraryId, $kind->value, $tmdbId, $exceptId],
        );

        return $row === null ? null : Title::fromRow($row);
    }

    /**
     * A person's decision about the record of a movie or show.
     *
     * @param string|null $status null to leave it as it is
     */
    public function decideRecord(int $id, ?int $tmdbId, bool $locked, ?string $status = null): void
    {
        $this->execute(
            'UPDATE ' . $this->table('titles') . ' SET tmdb_id = ?, match_locked = ?,
                 metadata_status = COALESCE(?, metadata_status), updated_at = now()
             WHERE id = ?',
            [$tmdbId, $locked, $status, $id],
        );
    }

    /** Forgets what a person wrote, in a title and everything below it. */
    public function unlockFields(int $id): void
    {
        $titles = $this->table('titles');
        $this->execute(
            "WITH RECURSIVE tree AS (
                 SELECT id FROM {$titles} WHERE id = ?
                 UNION ALL SELECT c.id FROM {$titles} AS c JOIN tree ON c.parent_id = tree.id
             )
             UPDATE {$titles} SET locked_fields = '[]', updated_at = now() WHERE id IN (SELECT id FROM tree)",
            [$id],
        );
    }

    /**
     * Writes what a person typed and keeps it from automation.
     *
     * @param array<string, string|int|null> $values by column: name with sort_name and search_name, overview,
     *                                            content_rating with rating_age
     * @param list<string>               $fields to add to the locked ones
     */
    public function correct(int $id, array $values, array $fields): void
    {
        $set = implode(', ', array_map(static fn (string $column): string => "{$column} = ?", array_keys($values)));
        $row = $this->row('SELECT locked_fields FROM ' . $this->table('titles') . ' WHERE id = ?', [$id]);

        if ($row === null) {
            return;
        }

        $locked = json_decode((string) $row['locked_fields'], true);
        $locked = array_values(array_unique([...(is_array($locked) ? $locked : []), ...$fields]));
        $this->execute(
            'UPDATE ' . $this->table('titles') . " SET {$set}, locked_fields = ?, updated_at = now() WHERE id = ?",
            [...array_values($values), json_encode($locked, JSON_THROW_ON_ERROR), $id],
        );
    }

    /** @return list<string> the fields of a title a person wrote, which automation keeps */
    public function lockedFields(int $id): array
    {
        $row    = $this->row('SELECT locked_fields FROM ' . $this->table('titles') . ' WHERE id = ?', [$id]);
        $locked = json_decode((string) ($row['locked_fields'] ?? '[]'), true);

        return is_array($locked) ? array_values(array_filter($locked, is_string(...))) : [];
    }

    /** Gives one field a person wrote back to automation, keeping its value for now. */
    public function unlockField(int $id, string $field): void
    {
        $row = $this->row('SELECT locked_fields FROM ' . $this->table('titles') . ' WHERE id = ?', [$id]);

        if ($row === null) {
            return;
        }

        $locked = json_decode((string) $row['locked_fields'], true);
        $locked = array_values(array_diff(is_array($locked) ? $locked : [], [$field]));
        $this->execute(
            'UPDATE ' . $this->table('titles') . ' SET locked_fields = ?, updated_at = now() WHERE id = ?',
            [json_encode($locked, JSON_THROW_ON_ERROR), $id],
        );
    }

    public function unlinkFile(int $fileId): void
    {
        $this->execute('DELETE FROM ' . $this->table('title_files') . ' WHERE media_file_id = ?', [$fileId]);
    }

    /** Makes the files of one title play another instead. Call inside a transaction. */
    public function moveFiles(int $fromId, int $toId): void
    {
        $table = $this->table('title_files');
        $this->execute(
            "INSERT INTO {$table} (title_id, media_file_id, part_number, version_label)
             SELECT ?, media_file_id, part_number, version_label FROM {$table} WHERE title_id = ?
             ON CONFLICT (title_id, media_file_id) DO NOTHING",
            [$toId, $fromId],
        );
        $this->execute("DELETE FROM {$table} WHERE title_id = ?", [$fromId]);
    }

    public function setYear(int $id, int $year): void
    {
        $this->execute('UPDATE ' . $this->table('titles') . ' SET year = ?, updated_at = now() WHERE id = ?', [$year, $id]);
    }

    /** The season of a show, created if it is new. */
    public function season(int $showId, int $number): int
    {
        $titles = $this->table('titles');
        $found  = $this->row("SELECT id FROM {$titles} WHERE kind = 'season' AND parent_id = ? AND season_number = ?", [$showId, $number]);

        $found ??= $this->row(
            "INSERT INTO {$titles} (kind, parent_id, name, sort_name, search_name, season_number)
             VALUES ('season', ?, '', '', '', ?) RETURNING id",
            [$showId, $number],
        );

        return (int) $found['id'];
    }

    /**
     * The episode of a season, created if it is new. A name is only filled in
     * where there is none.
     */
    public function episode(int $seasonId, int $season, int $number, string $name, string $key): int
    {
        $titles = $this->table('titles');
        $found  = $this->row(
            "SELECT * FROM {$titles} WHERE kind = 'episode' AND parent_id = ? AND episode_number = ?",
            [$seasonId, $number],
        );

        if ($found === null) {
            return (int) $this->row(
                "INSERT INTO {$titles} (kind, parent_id, name, recognized_name, sort_name, search_name, season_number, episode_number)
                 VALUES ('episode', ?, ?, ?, ?, ?, ?, ?) RETURNING id",
                [$seasonId, $name, $name, $key, $key, $season, $number],
            )['id'];
        }

        $episode = Title::fromRow($found);

        if ($episode->name === '' && $name !== '' && ! $episode->matchLocked) {
            $this->execute(
                "UPDATE {$titles} SET name = ?, recognized_name = ?, sort_name = ?, search_name = ?, updated_at = now() WHERE id = ?",
                [$name, $name, $key, $key, $episode->id],
            );
        }

        return $episode->id;
    }

    /**
     * @return list<int> ids of the titles a file plays
     */
    public function titlesOfFile(int $fileId): array
    {
        $rows = $this->rows('SELECT title_id FROM ' . $this->table('title_files') . ' WHERE media_file_id = ? ORDER BY title_id', [$fileId]);

        return array_map(static fn (array $row): int => (int) $row['title_id'], $rows);
    }

    public function countFiles(int $titleId): int
    {
        return (int) $this->row('SELECT count(*) AS n FROM ' . $this->table('title_files') . ' WHERE title_id = ?', [$titleId])['n'];
    }

    /**
     * Makes a file play exactly these titles. Call inside a transaction.
     *
     * @param non-empty-list<int> $titleIds
     */
    public function linkFile(int $fileId, array $titleIds, int $part, ?string $version): void
    {
        $table = $this->table('title_files');
        $this->execute("DELETE FROM {$table} WHERE media_file_id = ? AND title_id NOT IN ?", [$fileId, $titleIds]);

        foreach ($titleIds as $titleId) {
            $this->execute(
                "INSERT INTO {$table} (title_id, media_file_id, part_number, version_label) VALUES (?, ?, ?, ?)
                 ON CONFLICT (title_id, media_file_id) DO UPDATE
                 SET part_number = excluded.part_number, version_label = excluded.version_label",
                [$titleId, $fileId, $part, $version],
            );
        }
    }

    /**
     * @return list<Title> The episodes of a show that have a file, in viewing order, specials last.
     */
    public function episodesWithFiles(int $showId): array
    {
        return $this->titles(
            'SELECT e.* FROM ' . $this->table('titles') . ' AS s
             JOIN ' . $this->table('titles') . ' AS e ON e.parent_id = s.id
             WHERE s.parent_id = ? AND EXISTS (SELECT 1 FROM ' . $this->table('title_files') . ' AS f WHERE f.title_id = e.id)
             ORDER BY (e.season_number = 0), e.season_number, e.episode_number',
            [$showId],
        );
    }

    /**
     * @param list<int> $titleIds
     *
     * @return list<array{title_id: int, media_file_id: int, part_number: int, version_label: string|null}>
     */
    public function files(array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        $rows = $this->rows(
            'SELECT title_id, media_file_id, part_number, version_label FROM ' . $this->table('title_files') . '
             WHERE title_id IN ? ORDER BY title_id, version_label NULLS FIRST, part_number, media_file_id',
            [$titleIds],
        );

        return array_map(static fn (array $row): array => [
            'title_id'      => (int) $row['title_id'],
            'media_file_id' => (int) $row['media_file_id'],
            'part_number'   => (int) $row['part_number'],
            'version_label' => $row['version_label'],
        ], $rows);
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, array{Title, Title}> each title found with the movie or show it belongs to, by id
     */
    public function withTop(array $titleIds): array
    {
        $titles = $this->table('titles');
        $rows   = [];

        foreach (array_chunk($titleIds, 1000) as $chunk) {
            array_push($rows, ...$this->rows(
                "SELECT t.*, COALESCE(g.id, p.id, t.id) AS top_id FROM {$titles} AS t
                 LEFT JOIN {$titles} AS p ON p.id = t.parent_id
                 LEFT JOIN {$titles} AS g ON g.id = p.parent_id
                 WHERE t.id IN ?",
                [$chunk],
            ));
        }

        $tops = [];

        foreach (array_chunk(array_values(array_unique(array_column($rows, 'top_id'))), 1000) as $chunk) {
            foreach ($this->titles("SELECT * FROM {$titles} WHERE id IN ?", [$chunk]) as $top) {
                $tops[$top->id] = $top;
            }
        }

        $found = [];

        foreach ($rows as $row) {
            $found[(int) $row['id']] = [Title::fromRow($row), $tops[(int) $row['top_id']]];
        }

        return $found;
    }

    /**
     * The minimum ages of the movies and shows each file plays (PRO-05).
     *
     * @param list<int> $fileIds
     *
     * @return array<int, list<int|null>> by file id; files linked to nothing are absent
     */
    public function ageOfFiles(array $fileIds): array
    {
        return array_map(array_values(...), $this->topsOfFiles($fileIds));
    }

    /**
     * The movies and shows each file plays, with their minimum ages: an episode counts as its
     * show, so a file of several episodes of one show plays one show.
     *
     * @param list<int> $fileIds
     *
     * @return array<int, array<int, int|null>> minimum age by movie or show id, by file id; files
     *                                          linked to nothing are absent
     */
    public function topsOfFiles(array $fileIds): array
    {
        $titles = $this->table('titles');
        $found  = [];

        foreach (array_chunk($fileIds, 1000) as $chunk) {
            $rows = $this->rows(
                "SELECT DISTINCT tf.media_file_id, top.id, top.rating_age FROM {$this->table('title_files')} AS tf
                 JOIN {$titles} AS t ON t.id = tf.title_id
                 LEFT JOIN {$titles} AS p ON p.id = t.parent_id
                 LEFT JOIN {$titles} AS g ON g.id = p.parent_id
                 JOIN {$titles} AS top ON top.id = COALESCE(g.id, p.id, t.id)
                 WHERE tf.media_file_id IN ?",
                [$chunk],
            );

            foreach ($rows as $row) {
                $found[(int) $row['media_file_id']][(int) $row['id']] = $row['rating_age'] === null ? null : (int) $row['rating_age'];
            }
        }

        return $found;
    }

    /**
     * @param list<int> $showIds
     *
     * @return array<int, list<Title>> the episodes of each show, by show id
     */
    public function episodes(array $showIds): array
    {
        if ($showIds === []) {
            return [];
        }

        $titles = $this->table('titles');
        $rows   = $this->rows(
            "SELECT e.*, s.parent_id AS show_id FROM {$titles} AS s
             JOIN {$titles} AS e ON e.parent_id = s.id
             WHERE s.kind = 'season' AND s.parent_id IN ?
             ORDER BY e.season_number, e.episode_number",
            [$showIds],
        );
        $found = [];

        foreach ($rows as $row) {
            $found[(int) $row['show_id']][] = Title::fromRow($row);
        }

        return $found;
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, array{top: int, kind: TitleKind}> by title id
     */
    public function places(array $titleIds): array
    {
        $titles = $this->table('titles');
        $found  = [];

        foreach (array_chunk($titleIds, 5000) as $chunk) {
            foreach (
                $this->rows(
                    "SELECT t.id, t.kind, COALESCE(g.id, p.id, t.id) AS top_id FROM {$titles} AS t
                 LEFT JOIN {$titles} AS p ON p.id = t.parent_id
                 LEFT JOIN {$titles} AS g ON g.id = p.parent_id
                 WHERE t.id IN ?",
                    [$chunk],
                ) as $row
            ) {
                $found[(int) $row['id']] = ['top' => (int) $row['top_id'], 'kind' => TitleKind::from($row['kind'])];
            }
        }

        return $found;
    }

    /**
     * @param list<int> $showIds
     *
     * @return list<array{id: int, show: int, season: int, episode: int, filed: bool}>
     */
    public function outline(array $showIds): array
    {
        if ($showIds === []) {
            return [];
        }

        $titles = $this->table('titles');
        $files  = $this->table('title_files');

        return array_map(static fn (array $row): array => [
            'id'      => (int) $row['id'],
            'show'    => (int) $row['show_id'],
            'season'  => (int) $row['season_number'],
            'episode' => (int) $row['episode_number'],
            'filed'   => (int) $row['filed'] === 1,
        ], $this->rows(
            "SELECT e.id, s.parent_id AS show_id, e.season_number, e.episode_number,
                    EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = e.id) AS filed
             FROM {$titles} AS s
             JOIN {$titles} AS e ON e.parent_id = s.id
             WHERE s.kind = 'season' AND s.parent_id IN ?",
            [$showIds],
        ));
    }

    public function hasFiles(int $topId): bool
    {
        $titles = $this->table('titles');
        $files  = $this->table('title_files');

        return $this->row(
            "SELECT 1 AS found FROM {$files} AS f
             JOIN {$titles} AS t ON t.id = f.title_id
             LEFT JOIN {$titles} AS p ON p.id = t.parent_id
             WHERE t.id = ? OR p.parent_id = ? LIMIT 1",
            [$topId, $topId],
        ) !== null;
    }

    /**
     * @return array<int, int> season title id by season number
     */
    public function seasonIds(int $showId): array
    {
        $rows = $this->rows(
            'SELECT season_number, id FROM ' . $this->table('titles') . " WHERE kind = 'season' AND parent_id = ?",
            [$showId],
        );

        return array_map('intval', array_column($rows, 'id', 'season_number'));
    }

    /**
     * The movies and episodes of a file, each with the file of the next part of
     * the same version, if there is one.
     *
     * @return list<array{title_id: int, next_file_id: int|null}>
     */
    public function partsOfFile(int $fileId): array
    {
        $links  = $this->table('title_files');
        $titles = $this->table('titles');
        $rows   = $this->rows(
            "SELECT f.title_id, (
                 SELECT n.media_file_id FROM {$links} AS n
                 WHERE n.title_id = f.title_id AND n.part_number > f.part_number
                     AND n.version_label IS NOT DISTINCT FROM f.version_label
                 ORDER BY n.part_number, n.media_file_id LIMIT 1
             ) AS next_file_id
             FROM {$links} AS f
             JOIN {$titles} AS t ON t.id = f.title_id
             WHERE f.media_file_id = ? AND t.kind IN ('movie', 'episode')
             ORDER BY f.title_id",
            [$fileId],
        );

        return array_map(static fn (array $row): array => [
            'title_id'     => (int) $row['title_id'],
            'next_file_id' => $row['next_file_id'] === null ? null : (int) $row['next_file_id'],
        ], $rows);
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
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $binds): array
    {
        $result = $this->db->query($sql, $binds);

        // Only reachable with DBDebug off; otherwise the driver has thrown.
        if ($result === false) {
            throw new DatabaseException('Catalog query failed.');
        }

        return $result->getResultArray();
    }

    /**
     * @param list<mixed> $binds
     *
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $binds): ?array
    {
        return $this->rows($sql, $binds)[0] ?? null;
    }

    /**
     * @param list<mixed> $binds
     */
    private function execute(string $sql, array $binds): void
    {
        if ($this->db->query($sql, $binds) === false) {
            throw new DatabaseException('Catalog query failed.');
        }
    }
}
