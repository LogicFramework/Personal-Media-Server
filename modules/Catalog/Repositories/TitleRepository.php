<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use Closure;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleKind;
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

    /**
     * Serializes linking within one library. Only meaningful inside a transaction.
     */
    public function lockLibrary(int $libraryId): void
    {
        $this->execute('SELECT pg_advisory_xact_lock(hashtext(?))', [$this->table('titles') . ':' . $libraryId]);
    }

    public function find(int $id): ?Title
    {
        $row = $this->row('SELECT * FROM ' . $this->table('titles') . ' WHERE id = ?', [$id]);

        return $row === null ? null : Title::fromRow($row);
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

    public function rename(int $id, string $key, string $name, ?int $year): void
    {
        $this->execute(
            'UPDATE ' . $this->table('titles') . ' SET match_key = ?, name = ?, recognized_name = ?, sort_name = ?,
                 search_name = ?, year = ?, updated_at = now()
             WHERE id = ?',
            [$key, $name, $name, $key, $key, $year, $id],
        );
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
     * Movies or shows of the given libraries that have at least one file, by name.
     *
     * @param list<int> $libraryIds
     *
     * @return list<Title>
     */
    public function page(TitleKind $kind, array $libraryIds, int $limit, int $offset): array
    {
        if ($libraryIds === []) {
            return [];
        }

        return $this->titles(
            'SELECT t.* FROM ' . $this->table('titles') . ' AS t
             WHERE t.kind = ? AND t.library_id IN ? AND ' . $this->playable($kind) . '
             ORDER BY t.sort_name, t.year, t.id LIMIT ? OFFSET ?',
            [$kind->value, $libraryIds, $limit, $offset],
        );
    }

    /**
     * @param list<int> $libraryIds
     */
    public function count(TitleKind $kind, array $libraryIds): int
    {
        if ($libraryIds === []) {
            return 0;
        }

        return (int) $this->row(
            'SELECT count(*) AS n FROM ' . $this->table('titles') . ' AS t
             WHERE t.kind = ? AND t.library_id IN ? AND ' . $this->playable($kind),
            [$kind->value, $libraryIds],
        )['n'];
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

    /** SQL telling whether the movie or show "t" has a file. */
    private function playable(TitleKind $kind): string
    {
        $files  = $this->table('title_files');
        $titles = $this->table('titles');

        return $kind === TitleKind::Movie
            ? "EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = t.id)"
            : "EXISTS (SELECT 1 FROM {$titles} AS s
                   JOIN {$titles} AS e ON e.parent_id = s.id
                   JOIN {$files} AS f ON f.title_id = e.id
                   WHERE s.parent_id = t.id)";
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
