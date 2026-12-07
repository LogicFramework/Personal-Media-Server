<?php

declare(strict_types=1);

namespace Modules\Sources\Tracking;

use Modules\Library\Repositories\Repository;

/**
 * Followed shows, their expected episodes and what the library and the profiles
 * already hold. It only reads library and activity tables; it writes only its own,
 * and nothing it writes is ever deleted by a scan.
 */
final class TrackingRepository extends Repository
{
    /**
     * Follows a library show (by its title) or a show by name. A show already tracked, under that name or as that library show, is reused.
     *
     * @return int the tracked series id
     */
    public function series(?int $showTitleId, string $name): int
    {
        $series = $this->table('tracked_series');

        if ($showTitleId !== null) {
            $show = $this->row('SELECT id, name FROM ' . $this->table('titles') . " WHERE id = ? AND kind = 'show'", [$showTitleId]);

            if ($show === null) {
                throw new \InvalidArgumentException('That is not a show.');
            }

            // A show that was followed by name before the library had it becomes the library's show.
            $named = $this->row(
                "UPDATE {$series} SET title_id = ? WHERE id = (SELECT id FROM {$series} WHERE title_id IS NULL AND search_name = public.pms_fold(?) AND NOT EXISTS (SELECT 1 FROM {$series} o WHERE o.title_id = ?) ORDER BY id LIMIT 1) RETURNING id",
                [$showTitleId, (string) $show['name'], $showTitleId],
            );

            if ($named !== null) {
                return (int) $named['id'];
            }

            $row = $this->row(
                "INSERT INTO {$series} (title_id, name, search_name) VALUES (?, ?, public.pms_fold(?))
                 ON CONFLICT (title_id) WHERE title_id IS NOT NULL DO UPDATE SET name = EXCLUDED.name RETURNING id",
                [$showTitleId, (string) $show['name'], (string) $show['name']],
            );

            return (int) $row['id'];
        }

        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 200) {
            throw new \InvalidArgumentException('A show needs a name of at most 200 characters.');
        }

        $known = $this->row("SELECT id FROM {$series} WHERE search_name = public.pms_fold(?) ORDER BY (title_id IS NULL) DESC, id LIMIT 1", [$name]);

        if ($known !== null) {
            return (int) $known['id'];
        }

        return (int) $this->row("INSERT INTO {$series} (name, search_name) VALUES (?, public.pms_fold(?)) RETURNING id", [$name, $name])['id'];
    }

    public function follow(int $profileId, int $seriesId, bool $includeSpecials): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('series_follows') . ' (profile_id, series_id, include_specials) VALUES (?, ?, ?)
             ON CONFLICT (profile_id, series_id) DO UPDATE SET include_specials = EXCLUDED.include_specials',
            [$profileId, $seriesId, $includeSpecials ? 'true' : 'false'],
        );
    }

    public function unfollow(int $profileId, int $seriesId): void
    {
        $this->execute('DELETE FROM ' . $this->table('series_follows') . ' WHERE profile_id = ? AND series_id = ?', [$profileId, $seriesId]);
    }

    /**
     * @return list<array{series_id: int, name: string, include_specials: bool}>
     */
    public function follows(int $profileId): array
    {
        return array_map(
            static fn (array $r): array => ['series_id' => (int) $r['series_id'], 'name' => (string) $r['name'], 'include_specials' => $r['include_specials'] === true || $r['include_specials'] === 't'],
            $this->rows(
                'SELECT f.series_id, s.name, f.include_specials FROM ' . $this->table('series_follows') . ' f JOIN ' . $this->table('tracked_series') . ' s ON s.id = f.series_id
                 WHERE f.profile_id = ? ORDER BY s.name, s.id',
                [$profileId],
            ),
        );
    }

    /** @return list<int> series somebody follows */
    public function followedSeries(): array
    {
        return array_map(static fn (array $r): int => (int) $r['series_id'], $this->rows('SELECT DISTINCT series_id FROM ' . $this->table('series_follows') . ' ORDER BY series_id'));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $seriesId): ?array
    {
        return $this->row('SELECT * FROM ' . $this->table('tracked_series') . ' WHERE id = ?', [$seriesId]);
    }

    /**
     * @return array{include_specials: bool}|null null when the profile does not follow the series
     */
    public function followOf(int $profileId, int $seriesId): ?array
    {
        $row = $this->row('SELECT include_specials FROM ' . $this->table('series_follows') . ' WHERE profile_id = ? AND series_id = ?', [$profileId, $seriesId]);

        return $row === null ? null : ['include_specials' => $row['include_specials'] === true || $row['include_specials'] === 't'];
    }

    /**
     * Assigns pending episode items to the shows people follow. A name that fits one tracked
     * show is matched; one that fits several, or an item without numbers, goes to review;
     * a name nobody follows stays pending.
     *
     * @return array{matched: int, review: int}
     */
    public function matchItems(): array
    {
        $items  = $this->table('external_items');
        $series = $this->table('tracked_series');

        $matched = $this->count(
            "WITH hit AS (
                SELECT i.id, min(s.id) AS series_id
                FROM {$items} i JOIN {$series} s ON s.search_name = public.pms_fold(i.name)
                WHERE i.match_status = 'pending' AND i.kind = 'episode' AND i.season_number IS NOT NULL AND i.episode_number IS NOT NULL
                GROUP BY i.id HAVING count(*) = 1
            ), done AS (
                UPDATE {$items} i SET series_id = hit.series_id, match_status = 'matched' FROM hit WHERE i.id = hit.id RETURNING i.id
            ) SELECT count(*) AS n FROM done",
        );

        $review = $this->count(
            "WITH hit AS (
                SELECT i.id FROM {$items} i JOIN {$series} s ON s.search_name = public.pms_fold(i.name)
                WHERE i.match_status = 'pending' AND i.kind = 'episode'
            ), done AS (
                UPDATE {$items} i SET match_status = 'review' FROM hit WHERE i.id = hit.id RETURNING i.id
            ) SELECT count(*) AS n FROM done",
        );

        return ['matched' => $matched, 'review' => $review];
    }

    /**
     * Gives a show tracked by name the library show of the same name, when there is exactly one.
     */
    public function attachLibraryShow(int $seriesId): void
    {
        $this->execute(
            'UPDATE ' . $this->table('tracked_series') . " s SET title_id = t.id FROM ({$this->oneShowSql()}) t
             WHERE s.id = ? AND s.title_id IS NULL AND t.search_name = s.search_name
             AND NOT EXISTS (SELECT 1 FROM " . $this->table('tracked_series') . ' o WHERE o.title_id = t.id)',
            [$seriesId],
        );
    }

    /**
     * Expected episodes from the library's metadata and files, added or completed, never removed.
     */
    public function syncFromLibrary(int $seriesId): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('tracked_episodes') . ' (series_id, season_number, episode_number, air_date, title_id)
             SELECT s.id, e.season_number, e.episode_number, e.release_date, e.id
             FROM ' . $this->table('tracked_series') . ' s
             JOIN ' . $this->table('titles') . ' season ON season.parent_id = s.title_id AND season.kind = \'season\'
             JOIN ' . $this->table('titles') . ' e ON e.parent_id = season.id AND e.kind = \'episode\'
             WHERE s.id = ? AND e.season_number IS NOT NULL AND e.episode_number IS NOT NULL
               AND (e.release_date IS NOT NULL OR EXISTS (SELECT 1 FROM ' . $this->table('title_files') . ' tf WHERE tf.title_id = e.id))
             ON CONFLICT (series_id, season_number, episode_number) DO UPDATE SET
                 air_date = COALESCE(EXCLUDED.air_date, ' . $this->table('tracked_episodes') . '.air_date), title_id = EXCLUDED.title_id',
            [$seriesId],
        );
    }

    /**
     * Episodes the sources published, added or completed, never removed. The earliest report counts as the publication.
     */
    public function syncFromItems(int $seriesId): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table('tracked_episodes') . ' (series_id, season_number, episode_number, published_at)
             SELECT series_id, season_number, episode_number, min(COALESCE(published_at, first_seen_at))
             FROM ' . $this->table('external_items') . " WHERE series_id = ? AND kind = 'episode' AND match_status = 'matched' AND season_number IS NOT NULL AND episode_number IS NOT NULL
             GROUP BY series_id, season_number, episode_number
             ON CONFLICT (series_id, season_number, episode_number) DO UPDATE SET
                 published_at = LEAST(COALESCE(" . $this->table('tracked_episodes') . '.published_at, EXCLUDED.published_at), EXCLUDED.published_at)',
            [$seriesId],
        );
    }

    /**
     * @return list<array<string, mixed>> the expected episodes with whether a present file exists
     */
    public function episodes(int $seriesId): array
    {
        return $this->rows(
            'SELECT te.season_number, te.episode_number, te.air_date, te.published_at, te.title_id,
                    EXISTS (SELECT 1 FROM ' . $this->table('title_files') . ' tf JOIN ' . $this->table('media_files') . " mf ON mf.id = tf.media_file_id
                            WHERE tf.title_id = te.title_id AND mf.status = 'present') AS in_library
             FROM " . $this->table('tracked_episodes') . ' te WHERE te.series_id = ? ORDER BY te.season_number, te.episode_number',
            [$seriesId],
        );
    }

    /**
     * @param list<int> $titleIds
     *
     * @return array<int, array{state: string, at: string|null}> the profile's own progress, read where it lives
     */
    public function progress(int $profileId, array $titleIds): array
    {
        if ($titleIds === []) {
            return [];
        }

        $marks = implode(', ', array_fill(0, count($titleIds), '?'));
        $out   = [];

        foreach ($this->rows('SELECT title_id, state, last_played_at FROM ' . $this->table('playback_progress') . " WHERE profile_id = ? AND title_id IN ({$marks})", [$profileId, ...$titleIds]) as $row) {
            $out[(int) $row['title_id']] = ['state' => (string) $row['state'], 'at' => $row['last_played_at'] === null ? null : (string) $row['last_played_at']];
        }

        return $out;
    }

    private function count(string $sql): int
    {
        return (int) ($this->row($sql)['n'] ?? 0);
    }

    /** Shows whose name is held by no other show. */
    private function oneShowSql(): string
    {
        $titles = $this->table('titles');

        return "SELECT t.id, t.search_name FROM {$titles} t WHERE t.kind = 'show' AND (SELECT count(*) FROM {$titles} o WHERE o.kind = 'show' AND o.search_name = t.search_name) = 1";
    }
}
