<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\MetadataState;
use Modules\Catalog\Services\MetadataTarget;
use Modules\Catalog\Services\SeasonTarget;
use Modules\Catalog\Services\Title;
use Modules\Catalog\Services\TitleDetails;
use Modules\Catalog\Services\TitleKey;
use Modules\Catalog\Services\TitleKind;

/**
 * The metadata columns of the titles table.
 */
class TitleMetadataRepository
{
    /** Columns a source fills that may stay empty. */
    private const OPTIONAL = ['original_name', 'release_date', 'runtime_ms', 'overview', 'rating', 'content_rating'];

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return list<MetadataTarget>
     */
    public function pending(int $retryFailedAfterHours, int $limit): array
    {
        $titles = $this->table('titles');
        $files  = $this->table('title_files');

        $rows = $this->rows(
            "SELECT t.* FROM {$titles} AS t
             WHERE t.kind IN ('movie', 'show')
               AND (t.metadata_status = 'pending'
                    OR (t.metadata_status = 'failed' AND t.metadata_attempted_at < now() - make_interval(hours => ?)))
               AND (NOT t.match_locked OR t.tmdb_id IS NOT NULL)
               AND (EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = t.id)
                    OR EXISTS (SELECT 1 FROM {$titles} AS s
                               JOIN {$titles} AS e ON e.parent_id = s.id
                               JOIN {$files} AS f ON f.title_id = e.id
                               WHERE s.parent_id = t.id))
             ORDER BY t.metadata_attempted_at NULLS FIRST, t.id
             LIMIT ?",
            [$retryFailedAfterHours, $limit],
        );

        return array_map(fn (array $row): MetadataTarget => new MetadataTarget(
            (int) $row['id'],
            TitleKind::from($row['kind']),
            (int) $row['library_id'],
            $row['recognized_name'] !== '' ? $row['recognized_name'] : $row['name'],
            (string) $row['match_key'],
            $row['year'] === null ? null : (int) $row['year'],
            $row['tmdb_id'] === null ? null : (int) $row['tmdb_id'],
            in_array($row['match_locked'], [true, 't', '1', 1], true),
        ), $rows);
    }

    /**
     * @return list<SeasonTarget>
     */
    public function pendingSeasons(int $limit): array
    {
        $titles = $this->table('titles');
        $files  = $this->table('title_files');
        $filed  = "EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = e.id)";

        $seasons = $this->rows(
            "SELECT s.id, s.season_number, p.tmdb_id FROM {$titles} AS s
             JOIN {$titles} AS p ON p.id = s.parent_id
             WHERE s.kind = 'season' AND p.metadata_status = 'matched' AND p.tmdb_id IS NOT NULL
               AND EXISTS (SELECT 1 FROM {$titles} AS e WHERE e.parent_id = s.id AND {$filed}
                           AND (s.metadata_fetched_at IS NULL OR e.metadata_fetched_at IS NULL))
             ORDER BY s.metadata_attempted_at NULLS FIRST, s.id
             LIMIT ?",
            [$limit],
        );
        $found = [];

        foreach ($seasons as $season) {
            $episodes = $this->rows(
                "SELECT e.id, e.episode_number FROM {$titles} AS e WHERE e.parent_id = ? AND {$filed} ORDER BY e.episode_number",
                [(int) $season['id']],
            );
            $found[] = new SeasonTarget(
                (int) $season['id'],
                (int) $season['tmdb_id'],
                (int) $season['season_number'],
                array_map('intval', array_column($episodes, 'id', 'episode_number')),
            );
        }

        return $found;
    }

    public function isTaken(int $libraryId, TitleKind $kind, int $tmdbId, int $exceptId): bool
    {
        return $this->rows(
            'SELECT 1 FROM ' . $this->table('titles') . ' WHERE library_id = ? AND kind = ? AND tmdb_id = ? AND id <> ?',
            [$libraryId, $kind->value, $tmdbId, $exceptId],
        ) !== [];
    }

    /**
     * Sets the state of a title if its identity is still the one that was read.
     * Inside a transaction the row then stays locked until the end of it.
     */
    public function claim(MetadataTarget $target, MetadataState $state): bool
    {
        return $this->rows(
            'UPDATE ' . $this->table('titles') . ' SET metadata_status = ?, metadata_attempted_at = now(), updated_at = now()
             WHERE id = ? AND match_key IS NOT DISTINCT FROM ? AND year IS NOT DISTINCT FROM ? AND match_locked = ?
             RETURNING id',
            [$state->value, $target->id, $target->matchKey, $target->year, $target->matchLocked ? 'true' : 'false'],
        ) !== [];
    }

    /** Whether the show of a season is still matched to this record; locks it if so. */
    public function lockShowOf(int $seasonId, int $tmdbId): bool
    {
        $titles = $this->table('titles');

        return $this->rows(
            "SELECT p.id FROM {$titles} AS s JOIN {$titles} AS p ON p.id = s.parent_id
             WHERE s.id = ? AND p.tmdb_id = ? AND p.metadata_status = 'matched' FOR UPDATE OF p",
            [$seasonId, $tmdbId],
        ) !== [];
    }

    public function touch(int $id): void
    {
        $this->execute('UPDATE ' . $this->table('titles') . ' SET metadata_attempted_at = now() WHERE id = ?', [$id]);
    }

    /** Fills the metadata of a title, keeping locked fields and, where none is given, the name. */
    public function write(int $id, TitleDetails $details): void
    {
        $locked = $this->lockedFields($id);

        if ($locked === null) {
            return;
        }

        $values = [
            'original_name'  => $details->originalName,
            'release_date'   => $details->releaseDate,
            'runtime_ms'     => $details->runtimeMs,
            'overview'       => $details->overview,
            'rating'         => $details->rating,
            'content_rating' => $details->contentRating,
        ];

        if ($details->tmdbId !== null) {
            $values['tmdb_id'] = $details->tmdbId;
        }

        $values = array_diff_key($values, array_flip($locked));

        if ($details->name !== null && ! in_array('name', $locked, true)) {
            $key    = TitleKey::of($details->name);
            $values += ['name' => $details->name, 'sort_name' => $key, 'search_name' => $key];
        }

        $values['metadata_status']     = MetadataState::Matched->value;
        $values['metadata_fetched_at'] = $details->fetchedAt->format('Y-m-d H:i:sP');
        $this->update($id, $values);
    }

    /**
     * Discards what a source said about a title and everything below it, leaving
     * the names from the files. Locked fields stay.
     */
    public function forget(int $id): void
    {
        $titles = $this->table('titles');
        $rows   = $this->rows(
            "WITH RECURSIVE tree AS (
                 SELECT id FROM {$titles} WHERE id = ?
                 UNION ALL SELECT c.id FROM {$titles} AS c JOIN tree ON c.parent_id = tree.id
             )
             SELECT t.id, t.recognized_name FROM {$titles} AS t JOIN tree ON tree.id = t.id",
            [$id],
        );

        foreach ($rows as $row) {
            $locked = $this->lockedFields((int) $row['id']) ?? [];
            $values = array_diff_key(array_fill_keys(self::OPTIONAL, null), array_flip($locked));

            if (! in_array('name', $locked, true)) {
                $name = $row['recognized_name'];
                $key  = $name === '' ? '' : TitleKey::of($name);
                $values += ['name' => $name, 'sort_name' => $key, 'search_name' => $key];
            }

            $values['tmdb_id']               = null;
            $values['metadata_status']       = MetadataState::Pending->value;
            $values['metadata_attempted_at'] = null;
            $values['metadata_fetched_at']   = null;
            $this->update((int) $row['id'], $values);
        }
    }

    /**
     * @param list<MetadataState> $states
     *
     * @return list<Title>
     */
    public function inStates(array $states, int $limit, int $offset): array
    {
        return array_map(Title::fromRow(...), $this->rows(
            'SELECT * FROM ' . $this->table('titles') . " WHERE kind IN ('movie', 'show') AND metadata_status IN ?
             ORDER BY sort_name, year, id LIMIT ? OFFSET ?",
            [$this->values($states), $limit, $offset],
        ));
    }

    /**
     * @param list<MetadataState> $states
     */
    public function countInStates(array $states): int
    {
        return (int) $this->rows(
            'SELECT count(*) AS n FROM ' . $this->table('titles') . " WHERE kind IN ('movie', 'show') AND metadata_status IN ?",
            [$this->values($states)],
        )[0]['n'];
    }

    /**
     * @param list<MetadataState> $states
     */
    public function reset(array $states): int
    {
        return count($this->rows(
            'UPDATE ' . $this->table('titles') . " SET metadata_status = 'pending', metadata_attempted_at = NULL, updated_at = now()
             WHERE kind IN ('movie', 'show') AND metadata_status IN ? RETURNING id",
            [$this->values($states)],
        ));
    }

    /**
     * @param list<int> $titleIds
     *
     * @return list<int>
     */
    public function matched(array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        return array_map('intval', array_column($this->rows(
            'SELECT id FROM ' . $this->table('titles') . " WHERE id IN ? AND metadata_status = 'matched'",
            [$titleIds],
        ), 'id'));
    }

    /**
     * @return list<string>|null null when there is no such title
     */
    private function lockedFields(int $id): ?array
    {
        $row = $this->rows('SELECT locked_fields FROM ' . $this->table('titles') . ' WHERE id = ? FOR UPDATE', [$id])[0] ?? null;

        if ($row === null) {
            return null;
        }

        $locked = json_decode((string) $row['locked_fields'], true);

        return is_array($locked) ? array_values(array_filter($locked, is_string(...))) : [];
    }

    /**
     * @param array<string, mixed> $values by column name, none of them from outside this class
     */
    private function update(int $id, array $values): void
    {
        $set = implode(', ', array_map(static fn (string $column): string => "{$column} = ?", array_keys($values)));
        $this->execute(
            'UPDATE ' . $this->table('titles') . " SET {$set}, updated_at = now() WHERE id = ?",
            [...array_values($values), $id],
        );
    }

    /**
     * @param list<MetadataState> $states
     *
     * @return list<string>
     */
    private function values(array $states): array
    {
        return array_map(static fn (MetadataState $state): string => $state->value, $states);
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
