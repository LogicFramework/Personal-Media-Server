<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use App\Database\Dialect;
use App\Database\Writes;
use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use DateTimeInterface;
use Modules\Catalog\Services\Collection;
use Modules\Catalog\Services\CollectionTarget;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Support\Scope;
use Modules\Catalog\Services\TitleKey;

/**
 * The collections table and the link from movies to it. Lookups for browsing
 * are limited to the libraries they are given, and count only movies with a file.
 */
class CollectionRepository
{
    /** From this many characters on a name may differ by typos. */
    private const FUZZY_FROM = 4;

    /** pg_trgm's word similarity from which a name counts as meant. */
    private const SIMILARITY = '0.4';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Notes a collection a source named, and what it is called now.
     *
     * @return int the id of the collection
     */
    public function upsert(int $tmdbId, string $name, DateTimeInterface $fetchedAt): int
    {
        $key = TitleKey::of($name);

        $this->execute(
            'INSERT INTO ' . $this->table('collections') . ' (tmdb_id, name, sort_name, search_name, fetched_at)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (tmdb_id) DO UPDATE
                SET name = EXCLUDED.name, sort_name = EXCLUDED.sort_name, search_name = EXCLUDED.search_name,
                    fetched_at = EXCLUDED.fetched_at',
            [$tmdbId, $name, $key, $key, $fetchedAt->format('Y-m-d H:i:sP')],
        );

        return (int) $this->rows('SELECT id FROM ' . $this->table('collections') . ' WHERE tmdb_id = ?', [$tmdbId])[0]['id'];
    }

    /** Says which collection a movie belongs to; null for none. The movie counts as looked at either way. */
    public function link(int $titleId, ?int $collectionId): void
    {
        $this->execute(
            'UPDATE ' . $this->table('titles') . ' SET collection_id = ?, collection_checked = true WHERE id = ?',
            [$collectionId, $titleId],
        );
    }

    /**
     * Collections of movies whose own record is not fetched yet, or is getting
     * old, those tried longest ago first.
     *
     * @return list<CollectionTarget>
     */
    public function pendingDetails(int $retryAfterHours, ?int $refreshAfterDays, int $limit): array
    {
        $titles = $this->table('titles');
        $stale  = $refreshAfterDays === null ? '' : 'OR c.details_fetched_at < days_ago(?)';
        $rows   = $this->rows(
            'SELECT c.id, c.tmdb_id FROM ' . $this->table('collections') . " AS c
             WHERE EXISTS (SELECT 1 FROM {$titles} AS t WHERE t.collection_id = c.id)
               AND (c.details_fetched_at IS NULL {$stale})
               AND (c.details_attempted_at IS NULL OR c.details_attempted_at < hours_ago(?))
             ORDER BY c.details_attempted_at NULLS FIRST, c.id LIMIT ?",
            $refreshAfterDays === null ? [$retryAfterHours, $limit] : [$refreshAfterDays, $retryAfterHours, $limit],
        );

        return array_map(static fn (array $row): CollectionTarget => new CollectionTarget((int) $row['id'], (int) $row['tmdb_id']), $rows);
    }

    /**
     * @param list<array{tmdb_id: int, name: string, release_date: string|null}> $parts
     *
     * @return bool false when the collection is gone
     */
    public function saveDetails(int $id, string $name, ?string $overview, DateTimeInterface $fetchedAt, array $parts = []): bool
    {
        $key  = TitleKey::of($name);
        $time = $fetchedAt->format('Y-m-d H:i:sP');

        $saved = Writes::update(
            $this->db,
            $this->table('collections'),
            'name = ?, sort_name = ?, search_name = ?, overview = ?, fetched_at = ?, details_fetched_at = ?, details_attempted_at = now()',
            [$name, $key, $key, $overview, $time, $time],
            'id = ?',
            [$id],
        ) !== [];

        if ($saved) {
            $this->execute('DELETE FROM ' . $this->table('collection_parts') . ' WHERE collection_id = ?', [$id]);

            foreach ($parts as $part) {
                $this->execute(
                    'INSERT INTO ' . $this->table('collection_parts') . ' (collection_id, tmdb_id, name, release_date) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                    [$id, $part['tmdb_id'], $part['name'], $part['release_date']],
                );
            }
        }

        return $saved;
    }

    /**
     * The released movies of a collection that no library holds a present file of.
     *
     * @return list<array{name: string, release_date: string, tmdb_id: int}> earliest first
     */
    public function missingParts(int $id, string $today): array
    {
        $titles = $this->table('titles');

        return array_map(static fn (array $row): array => ['name' => (string) $row['name'], 'release_date' => (string) $row['release_date'], 'tmdb_id' => (int) $row['tmdb_id']], $this->rows(
            'SELECT p.name, p.release_date, p.tmdb_id FROM ' . $this->table('collection_parts') . " AS p
             WHERE p.collection_id = ? AND p.release_date IS NOT NULL AND p.release_date <= ?
               AND NOT EXISTS (SELECT 1 FROM {$titles} AS t
                   JOIN {$this->table('title_files')} AS f ON f.title_id = t.id
                   JOIN {$this->table('media_files')} AS m ON m.id = f.media_file_id AND m.status = 'present'
                   WHERE t.kind = 'movie' AND t.tmdb_id = p.tmdb_id AND t.metadata_status = 'matched')
             ORDER BY p.release_date, p.tmdb_id",
            [$id, $today],
        ));
    }

    /** Notes a try that gave nothing, so that others come first and this one waits. */
    public function touchDetails(int $id): void
    {
        $this->execute('UPDATE ' . $this->table('collections') . ' SET details_attempted_at = now() WHERE id = ?', [$id]);
    }

    /**
     * Collections no movie belongs to, and those fetched longer ago than this.
     *
     * @return list<int>
     */
    public function unusedOrOlderThan(int $days): array
    {
        return array_map('intval', array_column($this->rows(
            'SELECT c.id FROM ' . $this->table('collections') . ' AS c
             WHERE c.fetched_at < days_ago(?)
                OR NOT EXISTS (SELECT 1 FROM ' . $this->table('titles') . ' AS t WHERE t.collection_id = c.id)',
            [$days],
        ), 'id'));
    }

    /**
     * @param list<int> $ids
     */
    public function delete(array $ids): void
    {
        if ($ids !== []) {
            $this->execute('DELETE FROM ' . $this->table('collections') . ' WHERE id IN ?', [$ids]);
        }
    }

    /** The collection a movie belongs to. */
    public function ofTitle(int $titleId): ?Collection
    {
        $row = $this->rows(
            'SELECT c.* FROM ' . $this->table('collections') . ' AS c JOIN ' . $this->table('titles') . ' AS t ON t.collection_id = c.id
             WHERE t.id = ?',
            [$titleId],
        )[0] ?? null;

        return $row === null ? null : Collection::fromRow($row);
    }

    /**
     * @param list<int> $libraryIds
     */
    public function count(array $libraryIds, string $key): int
    {
        if ($libraryIds === []) {
            return 0;
        }

        [$where, $binds] = $this->listed($libraryIds, $key);

        return (int) $this->rows('SELECT count(*) AS n FROM ' . $this->table('collections') . " AS c WHERE {$where}", $binds)[0]['n'];
    }

    /**
     * @param list<int> $libraryIds
     * @param string    $key        part of a name, reduced like TitleKey::of(); empty for all
     *
     * @return list<Collection> by name
     */
    public function page(array $libraryIds, string $key, int $limit, int $offset): array
    {
        if ($libraryIds === []) {
            return [];
        }

        [$where, $binds] = $this->listed($libraryIds, $key);

        return array_map(Collection::fromRow(...), $this->rows(
            'SELECT c.* FROM ' . $this->table('collections') . " AS c WHERE {$where} ORDER BY c.sort_name, c.id LIMIT ? OFFSET ?",
            [...$binds, $limit, $offset],
        ));
    }

    /**
     * Collections whose name is meant, closest first.
     *
     * @param list<int> $libraryIds
     *
     * @return list<Collection>
     */
    public function search(array $libraryIds, string $key, int $limit, bool $typos = true): array
    {
        if ($libraryIds === [] || $key === '') {
            return [];
        }

        [$where, $binds] = $this->listed($libraryIds, $key, $typos);
        $sql             = Dialect::of($this->db);
        $name            = $sql->fold('c.search_name');

        return array_map(Collection::fromRow(...), $this->rows(
            'SELECT c.* FROM ' . $this->table('collections') . " AS c WHERE {$where}
             ORDER BY ({$name} = {$sql->fold('?')}) DESC,
                      COALESCE({$sql->closeness($sql->fold('?'), $name)}, 0) DESC, c.sort_name, c.id
             LIMIT ?",
            [...$binds, $key, $key, $limit],
        ));
    }

    /**
     * @param list<int> $libraryIds
     */
    public function find(int $id, array $libraryIds): ?Collection
    {
        if ($libraryIds === []) {
            return null;
        }

        [$where, $binds] = $this->listed($libraryIds, '');
        $row             = $this->rows(
            'SELECT c.* FROM ' . $this->table('collections') . " AS c WHERE c.id = ? AND {$where}",
            [$id, ...$binds],
        )[0] ?? null;

        return $row === null ? null : Collection::fromRow($row);
    }

    /**
     * The movies of collections with a file, in release order.
     *
     * @param list<int> $collectionIds
     * @param list<int> $libraryIds
     *
     * @return array<int, list<Title>> by collection id
     */
    public function movies(array $collectionIds, array $libraryIds): array
    {
        if ($collectionIds === [] || $libraryIds === []) {
            return [];
        }

        $binds = [$collectionIds];
        $scope = Scope::condition('t', $libraryIds, $binds);
        $rows  = $this->rows(
            'SELECT t.* FROM ' . $this->table('titles') . " AS t
             WHERE t.collection_id IN ? AND t.kind = 'movie' AND {$scope} AND " . $this->filed('t') . "
             ORDER BY COALESCE(t.release_date, printf('%04d-01-01', t.year)) NULLS LAST, t.sort_name, t.id",
            $binds,
        );
        $found = [];

        foreach ($rows as $row) {
            $found[(int) $row['collection_id']][] = Title::fromRow($row);
        }

        return $found;
    }

    /**
     * What lists show: collections with a movie that has a file, in a visible
     * library, whose name is meant.
     *
     * @param list<int> $libraryIds
     *
     * @return array{string, list<mixed>}
     */
    private function listed(array $libraryIds, string $key, bool $typos = true): array
    {
        $binds = [];
        $scope = Scope::condition('t', $libraryIds, $binds);
        $where = [
            'EXISTS (SELECT 1 FROM ' . $this->table('titles') . " AS t
                     WHERE t.collection_id = c.id AND t.kind = 'movie' AND {$scope} AND " . $this->filed('t') . ')',
        ];

        if ($key !== '') {
            $sql = Dialect::of($this->db);
            $name    = $sql->fold('c.search_name');
            $any     = [$sql->like($name, $sql->fold('?'))];
            $binds[] = (mb_strlen($key) < 2 ? '' : '%') . addcslashes($key, '\\%_') . '%';

            if ($typos && mb_strlen($key) >= self::FUZZY_FROM) {
                $any[]   = $sql->typo('?', $name, self::SIMILARITY);
                $binds[] = $key;
            }

            $where[] = '(' . implode(' OR ', $any) . ')';
        }

        return [implode(' AND ', $where), $binds];
    }

    private function filed(string $alias): string
    {
        return "EXISTS (SELECT 1 FROM {$this->table('title_files')} AS f WHERE f.title_id = {$alias}.id)";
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
            throw new DatabaseException('Catalog query failed.');
        }

        return $result->getResultArray();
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
