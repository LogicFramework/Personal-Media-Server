<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\AgeRatings;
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
    private const OPTIONAL = ['original_name', 'release_date', 'runtime_ms', 'overview', 'rating', 'content_rating', 'rating_age'];

    /**
     * Stands in metadata_attempted_at for "a person asked for a new lookup". It is
     * later than any real attempt, so such a title waits behind the others.
     */
    private const REQUESTED = '9999-12-31 00:00:00';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return list<MetadataTarget>
     */
    public function pending(int $retryAfterHours, int $limit, ?int $staleAfterDays = null): array
    {
        $titles = $this->table('titles');
        $files  = $this->table('title_files');
        $binds  = [$retryAfterHours];
        $stale  = '';

        if ($staleAfterDays !== null) {
            $stale = "OR (t.metadata_status = 'matched' AND t.tmdb_id IS NOT NULL
                          AND t.metadata_fetched_at < days_ago(?)
                          AND t.metadata_attempted_at < hours_ago(?))";
            array_push($binds, $staleAfterDays, $retryAfterHours);
        }

        // Movies matched before collections existed: asked once more for theirs.
        $stale .= " OR (t.kind = 'movie' AND t.metadata_status = 'matched' AND t.tmdb_id IS NOT NULL AND NOT t.collection_checked
                        AND (t.metadata_attempted_at IS NULL OR t.metadata_attempted_at < hours_ago(?)))";
        $binds[] = $retryAfterHours;

        // Movies and shows matched before what TMDB recommends beside them was kept: asked once more.
        $stale .= " OR (t.metadata_status = 'matched' AND t.tmdb_id IS NOT NULL AND NOT t.recommendations_checked
                        AND (t.metadata_attempted_at IS NULL OR t.metadata_attempted_at < hours_ago(?)))";
        $binds[] = $retryAfterHours;

        $stale  .= " OR (t.metadata_status = 'matched' AND t.tmdb_id IS NOT NULL AND t.metadata_attempted_at = ?)";
        $binds[] = self::REQUESTED;

        // The path of one of its files: whoever names files with an IMDb id has said which record it is.
        $media = $this->table('media_files');
        $path  = "CASE WHEN t.kind = 'movie'
            THEN (SELECT m.relative_path FROM {$files} AS f JOIN {$media} AS m ON m.id = f.media_file_id
                  WHERE f.title_id = t.id AND m.relative_path LIKE '%tt_______%' LIMIT 1)
            ELSE (SELECT m.relative_path FROM {$titles} AS s JOIN {$titles} AS e ON e.parent_id = s.id
                  JOIN {$files} AS f ON f.title_id = e.id JOIN {$media} AS m ON m.id = f.media_file_id
                  WHERE s.parent_id = t.id AND m.relative_path LIKE '%tt_______%' LIMIT 1)
        END";

        $rows = $this->rows(
            "SELECT t.*, {$path} AS imdb_path FROM {$titles} AS t
             WHERE t.kind IN ('movie', 'show')
               AND (t.metadata_status = 'pending'
                    OR (t.metadata_status = 'failed' AND t.metadata_attempted_at < hours_ago(?))
                    {$stale})
               AND (NOT t.match_locked OR t.tmdb_id IS NOT NULL)
               AND (EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = t.id)
                    OR EXISTS (SELECT 1 FROM {$titles} AS s
                               JOIN {$titles} AS e ON e.parent_id = s.id
                               JOIN {$files} AS f ON f.title_id = e.id
                               WHERE s.parent_id = t.id))
             ORDER BY t.metadata_attempted_at NULLS FIRST, t.id
             LIMIT ?",
            [...$binds, $limit],
        );

        $nfo = $this->nfoIds($rows);

        return array_map(fn (array $row): MetadataTarget => new MetadataTarget(
            (int) $row['id'],
            TitleKind::from($row['kind']),
            (int) $row['library_id'],
            $row['recognized_name'] !== '' ? $row['recognized_name'] : $row['name'],
            (string) $row['match_key'],
            $row['year'] === null ? null : (int) $row['year'],
            $row['tmdb_id'] === null ? null : (int) $row['tmdb_id'],
            $this->bool($row['match_locked']),
            $row['metadata_status'] === MetadataState::Matched->value,
            $nfo[(int) $row['id']]['imdb'] ?? (preg_match('/(?<![A-Za-z0-9])(tt\d{7,9})(?![0-9])/', (string) ($row['imdb_path'] ?? ''), $found) === 1 ? $found[1] : null),
            $nfo[(int) $row['id']]['tmdb'] ?? null,
            $nfo[(int) $row['id']]['tvdb'] ?? null,
        ), $rows);
    }

    /**
     * Every movie and show with the record numbers known for it: its TMDB record, else the one its
     * NFO files give, and the IMDb and TVDB numbers of its NFO files (REC-08). Nothing is asked of
     * TMDB.
     *
     * @return list<array{id: int, kind: TitleKind, name: string, tmdb: ?int, imdb: ?string, tvdb: ?int}>
     */
    public function recordIds(): array
    {
        $rows = $this->rows(
            "SELECT id, kind, name, tmdb_id FROM {$this->table('titles')} WHERE kind IN ('movie', 'show') ORDER BY id",
            [],
        );
        $nfo = $this->nfoIds($rows);

        return array_map(static function (array $row) use ($nfo): array {
            $id = (int) $row['id'];

            return [
                'id'   => $id,
                'kind' => TitleKind::from($row['kind']),
                'name' => (string) $row['name'],
                'tmdb' => $row['tmdb_id'] !== null ? (int) $row['tmdb_id'] : ($nfo[$id]['tmdb'] ?? null),
                'imdb' => $nfo[$id]['imdb'] ?? null,
                'tvdb' => $nfo[$id]['tvdb'] ?? null,
            ];
        }, $rows);
    }

    /**
     * The record numbers the NFO files of these movies and shows give (REC-08): a movie's from
     * the NFO of one of its files, a show's from the tvshow.nfo of one of its episodes. The
     * first NFO file read wins.
     *
     * @param list<array<string, mixed>> $rows titles
     *
     * @return array<int, array{tmdb: ?int, imdb: ?string, tvdb: ?int}> by title id
     */
    private function nfoIds(array $rows): array
    {
        $ids = [];

        foreach ($rows as $row) {
            $ids[$row['kind']][] = (int) $row['id'];
        }

        $titles  = $this->table('titles');
        $files   = $this->table('title_files');
        $links   = $this->table('media_file_nfo');
        $nfo     = $this->table('media_nfo');
        $anyId   = 'AND (n.tmdb_id IS NOT NULL OR n.imdb_id IS NOT NULL OR n.tvdb_id IS NOT NULL)';
        $queries = [
            TitleKind::Movie->value => "SELECT f.title_id AS id, n.tmdb_id, n.imdb_id, NULL AS tvdb_id
                FROM {$files} AS f
                JOIN {$links} AS l ON l.media_file_id = f.media_file_id
                JOIN {$nfo} AS n ON n.id = l.nfo_id
                WHERE f.title_id IN ? AND n.kind IN ('movie', 'link') {$anyId}
                ORDER BY n.id",
            TitleKind::Show->value => "SELECT s.parent_id AS id, n.tmdb_id, n.imdb_id, n.tvdb_id
                FROM {$titles} AS s
                JOIN {$titles} AS e ON e.parent_id = s.id
                JOIN {$files} AS f ON f.title_id = e.id
                JOIN {$links} AS l ON l.media_file_id = f.media_file_id
                JOIN {$nfo} AS n ON n.id = l.show_nfo_id
                WHERE s.parent_id IN ? AND n.kind IN ('tvshow', 'link') {$anyId}
                ORDER BY n.id",
        ];
        $found = [];

        foreach ($queries as $kind => $sql) {
            foreach (array_chunk($ids[$kind] ?? [], 500) as $chunk) {
                foreach ($this->rows($sql, [$chunk]) as $row) {
                    $found[(int) $row['id']] ??= [
                        'tmdb' => $row['tmdb_id'] === null ? null : (int) $row['tmdb_id'],
                        'imdb' => $row['imdb_id'],
                        'tvdb' => $row['tvdb_id'] === null ? null : (int) $row['tvdb_id'],
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<SeasonTarget>
     */
    public function pendingSeasons(int $retryAfterHours, int $limit, ?int $staleAfterDays = null): array
    {
        $titles = $this->table('titles');
        $files  = $this->table('title_files');
        $filed  = "EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = e.id)";
        $stale  = 'OR s.metadata_attempted_at = ?';
        $binds  = [self::REQUESTED];

        if ($staleAfterDays !== null) {
            $stale .= ' OR ((s.metadata_fetched_at < days_ago(?)
                          OR e.metadata_fetched_at < days_ago(?))
                         AND (s.metadata_attempted_at IS NULL OR s.metadata_attempted_at < hours_ago(?)))';
            array_push($binds, $staleAfterDays, $staleAfterDays, $retryAfterHours);
        }

        $seasons = $this->rows(
            "SELECT s.id, s.season_number, p.tmdb_id FROM {$titles} AS s
             JOIN {$titles} AS p ON p.id = s.parent_id
             WHERE s.kind = 'season' AND p.metadata_status = 'matched' AND p.tmdb_id IS NOT NULL
               AND EXISTS (SELECT 1 FROM {$titles} AS e WHERE e.parent_id = s.id AND {$filed}
                           AND (s.metadata_fetched_at IS NULL OR e.metadata_fetched_at IS NULL {$stale}))
             ORDER BY s.metadata_attempted_at NULLS FIRST, s.id
             LIMIT ?",
            [...$binds, $limit],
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
        return $this->changed(
            'UPDATE ' . $this->table('titles') . ' SET metadata_status = ?, metadata_attempted_at = now(), updated_at = now()
             WHERE id = ? AND match_key IS NOT DISTINCT FROM ? AND year IS NOT DISTINCT FROM ? AND match_locked = ?
               AND tmdb_id IS NOT DISTINCT FROM ?',
            [$state->value, $target->id, $target->matchKey, $target->year, $target->matchLocked, $target->tmdbId],
        ) > 0;
    }

    /** Whether the show of a season is still matched to this record; locks it if so. */
    public function lockShowOf(int $seasonId, int $tmdbId): bool
    {
        $titles = $this->table('titles');

        return $this->rows(
            "SELECT p.id FROM {$titles} AS s JOIN {$titles} AS p ON p.id = s.parent_id
             WHERE s.id = ? AND p.tmdb_id = ? AND p.metadata_status = 'matched'",
            [$seasonId, $tmdbId],
        ) !== [];
    }

    public function touch(int $id, bool $keepRequest = true): void
    {
        $this->execute(
            'UPDATE ' . $this->table('titles') . ' SET metadata_attempted_at = now()
             WHERE id = ? AND (metadata_attempted_at IS NOT ? OR ?)',
            [$id, self::REQUESTED, ! $keepRequest],
        );
    }

    /**
     * @param int $id a movie or show
     */
    /**
     * Has the matched movies or shows with these TMDB ids looked up again, as requestRefresh() does.
     *
     * @param list<int> $tmdbIds
     *
     * @return int how many titles were marked
     */
    public function requestRefreshOfRecords(TitleKind $kind, array $tmdbIds): int
    {
        $titles = $this->table('titles');
        $marked = 0;

        foreach (array_chunk($tmdbIds, 500) as $chunk) {
            $ids = array_map('intval', array_column($this->rows(
                "SELECT id FROM {$titles} WHERE kind = ? AND metadata_status = 'matched' AND tmdb_id IN ?",
                [$kind->value, $chunk],
            ), 'id'));

            foreach ($ids as $id) {
                $marked += $this->requestRefresh($id) ? 1 : 0;
            }
        }

        return $marked;
    }

    /**
     * @param list<int> $tmdbIds
     *
     * @return list<int> every matched movie or show, in any library, that is one of these records
     */
    public function allOfRecords(TitleKind $kind, array $tmdbIds): array
    {
        return $tmdbIds === [] ? [] : array_map('intval', array_column($this->rows(
            'SELECT id FROM ' . $this->table('titles') . " WHERE kind = ? AND metadata_status = 'matched' AND tmdb_id IN ? ORDER BY id",
            [$kind->value, $tmdbIds],
        ), 'id'));
    }

    /**
     * @param list<int> $tmdbIds
     *
     * @return list<array<string, mixed>> tmdb_id and rating_age of every matched movie or show, in any library, that is one of these records
     */
    public function ratingAgesOfRecords(TitleKind $kind, array $tmdbIds): array
    {
        return $tmdbIds === [] ? [] : $this->rows(
            'SELECT tmdb_id, rating_age FROM ' . $this->table('titles') . " WHERE kind = ? AND metadata_status = 'matched' AND tmdb_id IN ?",
            [$kind->value, $tmdbIds],
        );
    }

    /**
     * @param list<int> $tmdbIds
     *
     * @return array<int, int> the matched movie or show of each of these records that is one: title id by TMDB id
     */
    public function ofRecords(TitleKind $kind, array $tmdbIds): array
    {
        if ($tmdbIds === []) {
            return [];
        }

        return array_map('intval', array_column($this->rows(
            'SELECT id, tmdb_id FROM ' . $this->table('titles') . " WHERE kind = ? AND metadata_status = 'matched' AND tmdb_id IN ? ORDER BY id DESC",
            [$kind->value, $tmdbIds],
        ), 'id', 'tmdb_id'));
    }

    public function requestRefresh(int $id): bool
    {
        $titles  = $this->table('titles');
        $matched = $this->changed(
            "UPDATE {$titles} SET metadata_attempted_at = ?
             WHERE id = ? AND metadata_status = 'matched' AND tmdb_id IS NOT NULL",
            [self::REQUESTED, $id],
        );

        if ($matched > 0) {
            $this->execute(
                "UPDATE {$titles} SET metadata_attempted_at = ? WHERE parent_id = ? AND kind = 'season'",
                [self::REQUESTED, $id],
            );

            return true;
        }

        return $this->changed(
            "UPDATE {$titles} SET metadata_status = 'pending', metadata_attempted_at = NULL, updated_at = now()
             WHERE id = ? AND kind IN ('movie', 'show') AND (NOT match_locked OR tmdb_id IS NOT NULL)",
            [$id],
        ) > 0;
    }

    /**
     * Fills the metadata of a title, keeping locked fields. Where the source
     * gives no name, the one from the file returns: an older answer would
     * otherwise pass for a fresh one.
     */
    public function write(int $id, TitleDetails $details): void
    {
        $locked = $this->lockedFields($id);

        if ($locked === null) {
            return;
        }

        // The rating of an NFO file stands in where the source has none of a known age.
        $label = AgeRatings::label($details->contentRating);
        $age   = AgeRatings::age($details->contentRating, $details->ratingCountry);
        $nfo   = $this->recognizedRating($id);
        $byNfo = $label === null || ($age === null && $nfo['rating_age'] !== null);

        if ($byNfo) {
            ['content_rating' => $label, 'rating_age' => $age] = $nfo;
        }

        $values = [
            'original_name'  => $details->originalName,
            'release_date'   => $details->releaseDate,
            'runtime_ms'     => $details->runtimeMs,
            'overview'       => $details->overview ?? $this->recognizedOverview($id),
            'rating'         => $details->rating,
            'content_rating' => $label,
            'rating_age'     => $age,
        ];

        if ($details->tmdbId !== null) {
            $values['tmdb_id'] = $details->tmdbId;
        }

        // A rating set by hand is one field of two columns: its label and its age.
        if (in_array('content_rating', $locked, true)) {
            $locked[] = 'rating_age';
        }

        $values = array_diff_key($values, array_flip($locked));

        if (! in_array('name', $locked, true)) {
            $values += $this->names($details->name ?? $this->recognizedName($id));
        }

        $values['metadata_status']         = MetadataState::Matched->value;
        $values['metadata_fetched_at']     = $details->fetchedAt->format('Y-m-d H:i:sP');
        $values['recommendations_checked'] = 1;
        $values['rating_recognized']       = $byNfo ? 1 : 0;
        $this->update($id, $values);
    }

    /**
     * Discards what a source said about a title and, unless told otherwise,
     * everything below it, leaving the names from the files. Locked fields stay.
     *
     * @param bool $keepChoice keep the record number a person chose
     *
     * @return list<int> ids of the titles concerned
     */
    public function forget(int $id, bool $keepChoice = false, bool $below = true): array
    {
        $titles = $this->table('titles');
        $down   = $below ? "UNION ALL SELECT c.id FROM {$titles} AS c JOIN tree ON c.parent_id = tree.id" : '';
        $rows   = $this->rows(
            "WITH RECURSIVE tree AS (
                 SELECT id FROM {$titles} WHERE id = ?
                 {$down}
             )
             SELECT t.id, t.kind, t.match_locked FROM {$titles} AS t JOIN tree ON tree.id = t.id",
            [$id],
        );

        foreach ($rows as $row) {
            $locked = $this->lockedFields((int) $row['id']) ?? [];

            if (in_array('content_rating', $locked, true)) {
                $locked[] = 'rating_age';
            }

            $values = array_diff_key(array_fill_keys(self::OPTIONAL, null), array_flip($locked));

            if (! in_array('name', $locked, true)) {
                $values += $this->names($this->recognizedName((int) $row['id']));
            }

            // The plot of an NFO file returns, as the name from the file does.
            if (array_key_exists('overview', $values)) {
                $values['overview'] = $this->recognizedOverview((int) $row['id']);
            }

            if (array_key_exists('content_rating', $values)) {
                $values = array_replace($values, $this->recognizedRating((int) $row['id']));
            }

            if (! $keepChoice || ! $this->bool($row['match_locked'])) {
                $values['tmdb_id'] = null;
            }

            // What a source said about the collection goes too; a new lookup says it again.
            $values['collection_id']         = null;
            $values['metadata_status']       = MetadataState::Pending->value;
            $values['metadata_attempted_at'] = null;
            $values['metadata_fetched_at']   = null;
            $values['rating_recognized']     = 1;
            $this->update((int) $row['id'], $values);

            // What TMDB said a show has goes with the rest of its data; a new lookup says it again.
            if ($row['kind'] === TitleKind::Show->value) {
                $this->db->query('DELETE FROM ' . $this->table('expected_episodes') . ' WHERE show_id = ?', [(int) $row['id']]);
                $this->db->query('DELETE FROM ' . $this->table('expected_shows') . ' WHERE show_id = ?', [(int) $row['id']]);
            }
        }

        return array_map('intval', array_column($rows, 'id'));
    }

    /**
     * Titles holding something fetched longer ago than this, movies and shows
     * first.
     *
     * @return list<array{id: int, whole: bool}> whole: a movie or show, with all below it
     */
    public function fetchedBefore(int $days): array
    {
        return array_map(static fn (array $row): array => [
            'id'    => (int) $row['id'],
            'whole' => in_array($row['kind'], [TitleKind::Movie->value, TitleKind::Show->value], true),
        ], $this->rows(
            'SELECT id, kind FROM ' . $this->table('titles') . "
             WHERE metadata_fetched_at < days_ago(?)
             ORDER BY (kind IN ('movie', 'show')) DESC, id",
            [$days],
        ));
    }

    /** Puts unmatched movies and shows back in line when their lookup is this old. */
    public function resetUnmatchedBefore(int $days): int
    {
        return $this->changed(
            'UPDATE ' . $this->table('titles') . " SET metadata_status = 'pending', metadata_attempted_at = NULL, updated_at = now()
             WHERE kind IN ('movie', 'show') AND metadata_status IN ('review', 'none') AND NOT match_locked
               AND metadata_attempted_at < days_ago(?)",
            [$days],
        );
    }

    /**
     * Puts these titles back in line if they wait for a person.
     *
     * @param list<int> $titleIds
     */
    public function resetUnmatched(array $titleIds): void
    {
        if ($titleIds !== []) {
            $this->execute(
                'UPDATE ' . $this->table('titles') . " SET metadata_status = 'pending', metadata_attempted_at = NULL, updated_at = now()
                 WHERE id IN ? AND metadata_status IN ('review', 'none')",
                [$titleIds],
            );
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
            'SELECT t.* FROM ' . $this->table('titles') . ' AS t WHERE ' . $this->undecided() . '
             ORDER BY t.sort_name, t.year, t.id LIMIT ? OFFSET ?',
            [$this->values($states), $limit, $offset],
        ));
    }

    /**
     * @param list<MetadataState> $states
     */
    public function countInStates(array $states): int
    {
        return (int) $this->rows(
            'SELECT count(*) AS n FROM ' . $this->table('titles') . ' AS t WHERE ' . $this->undecided(),
            [$this->values($states)],
        )[0]['n'];
    }

    /**
     * @param list<MetadataState> $states
     */
    public function reset(array $states): int
    {
        return $this->changed(
            'UPDATE ' . $this->table('titles') . " SET metadata_status = 'pending', metadata_attempted_at = NULL, updated_at = now()
             WHERE kind IN ('movie', 'show') AND metadata_status IN ? AND NOT match_locked",
            [$this->values($states)],
        );
    }

    /**
     * @param list<int> $titleIds
     *
     * @return list<int>
     */
    /** @return array<int, list<int>> media file ids by title id of the matched episodes, part 1 first */
    public function episodeFiles(): array
    {
        $files = [];

        foreach (
            $this->db->query(
                "SELECT tf.title_id, tf.media_file_id
             FROM {$this->db->prefixTable('title_files')} AS tf
             JOIN {$this->db->prefixTable('titles')} AS t ON t.id = tf.title_id
             WHERE t.kind = 'episode' AND t.metadata_status = 'matched'
             ORDER BY tf.title_id, tf.part_number, tf.media_file_id",
            )->getResultArray() as $row
        ) {
            $files[(int) $row['title_id']][] = (int) $row['media_file_id'];
        }

        return $files;
    }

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
     * SQL telling whether the movie or show "t" waits for a person: it is in one
     * of the states bound to it, nobody decided about it, and it has a file.
     */
    private function undecided(): string
    {
        $files  = $this->table('title_files');
        $titles = $this->table('titles');

        return "t.kind IN ('movie', 'show') AND t.metadata_status IN ? AND NOT t.match_locked
            AND (EXISTS (SELECT 1 FROM {$files} AS f WHERE f.title_id = t.id)
                 OR EXISTS (SELECT 1 FROM {$titles} AS s
                            JOIN {$titles} AS e ON e.parent_id = s.id
                            JOIN {$files} AS f ON f.title_id = e.id
                            WHERE s.parent_id = t.id))";
    }

    /**
     * @return list<string>|null null when there is no such title
     */
    private function lockedFields(int $id): ?array
    {
        $row = $this->rows('SELECT locked_fields FROM ' . $this->table('titles') . ' WHERE id = ?', [$id])[0] ?? null;

        if ($row === null) {
            return null;
        }

        $locked = json_decode((string) $row['locked_fields'], true);

        return is_array($locked) ? array_values(array_filter($locked, is_string(...))) : [];
    }

    private function recognizedOverview(int $id): ?string
    {
        $row = $this->rows('SELECT recognized_overview FROM ' . $this->table('titles') . ' WHERE id = ?', [$id])[0] ?? null;

        return $row['recognized_overview'] ?? null;
    }

    /**
     * @return array{content_rating: string|null, rating_age: int|null} what an NFO file says
     */
    private function recognizedRating(int $id): array
    {
        $row = $this->rows('SELECT recognized_rating, recognized_rating_age FROM ' . $this->table('titles') . ' WHERE id = ?', [$id])[0] ?? [];
        $age = $row['recognized_rating_age'] ?? null;

        return ['content_rating' => $row['recognized_rating'] ?? null, 'rating_age' => $age === null ? null : (int) $age];
    }

    private function recognizedName(int $id): string
    {
        $row = $this->rows('SELECT recognized_name FROM ' . $this->table('titles') . ' WHERE id = ?', [$id])[0] ?? null;

        return (string) ($row['recognized_name'] ?? '');
    }

    /**
     * @return array{name: string, sort_name: string, search_name: string}
     */
    private function names(string $name): array
    {
        $key = $name === '' ? '' : TitleKey::of($name);

        return ['name' => $name, 'sort_name' => $key, 'search_name' => $key];
    }

    private function bool(mixed $value): bool
    {
        return in_array($value, [true, 't', '1', 1], true);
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

    /**
     * @param list<mixed> $binds
     *
     * @return int rows the statement changed
     */
    private function changed(string $sql, array $binds): int
    {
        $this->db->query($sql, $binds);

        return $this->db->affectedRows();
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
