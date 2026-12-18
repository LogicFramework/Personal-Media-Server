<?php

declare(strict_types=1);

namespace Modules\Catalog\Repositories;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Services\ExpectedEpisode;
use Modules\Catalog\Services\ExpectedShow;

/**
 * The episodes TMDB lists for each show (`expected_shows`, `expected_episodes`) and the questions
 * asked of them. A file counts only while it is `present`.
 */
class ExpectedEpisodeRepository
{
    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * Matched shows of enabled libraries that hold a file and were never asked about, or whose
     * turn has come.
     *
     * @return list<ExpectedShow>
     */
    public function due(string $now, int $limit): array
    {
        $rows = $this->rows(
            "SELECT s.id, s.tmdb_id FROM {$this->t('titles')} AS s
             JOIN {$this->t('libraries')} AS l ON l.id = s.library_id AND l.enabled = 1
             LEFT JOIN {$this->t('expected_shows')} AS x ON x.show_id = s.id
             WHERE s.kind = 'show' AND s.metadata_status = 'matched' AND s.tmdb_id IS NOT NULL
               AND (x.show_id IS NULL OR x.next_check_at <= ?)
               AND {$this->hasFile('s.id')}
             ORDER BY x.checked_at NULLS FIRST, s.id
             LIMIT ?",
            [$now, $limit],
        );
        $due = [];

        foreach ($rows as $row) {
            $counts = $this->rows(
                "SELECT season_number, COUNT(*) AS n FROM {$this->t('expected_episodes')} WHERE show_id = ? GROUP BY season_number",
                [(int) $row['id']],
            );
            $due[] = new ExpectedShow(
                (int) $row['id'],
                (int) $row['tmdb_id'],
                array_map('intval', array_column($counts, 'n', 'season_number')),
            );
        }

        return $due;
    }

    /**
     * Replaces what is stored of the given seasons and forgets the seasons TMDB no longer lists,
     * if the show still has the identity it was asked about. Seasons not named stay as they are.
     *
     * @param array<int, list<ExpectedEpisode>> $seasons fetched, by season number
     * @param list<int>                         $listed  every season number TMDB lists for the show
     */
    public function store(ExpectedShow $show, array $seasons, array $listed, string $now, string $nextCheck): bool
    {
        $stored = false;

        $this->db->transStart();

        $same = $this->rows("SELECT 1 FROM {$this->t('titles')} WHERE id = ? AND kind = 'show' AND tmdb_id = ?", [$show->id, $show->tmdbId]) !== [];

        if ($same) {
            $this->forgetSeasons($show->id, [...array_keys($seasons), ...$this->unlisted($show, $listed)]);

            foreach ($seasons as $episodes) {
                foreach ($episodes as $episode) {
                    $this->db->query(
                        "INSERT OR REPLACE INTO {$this->t('expected_episodes')} (show_id, season_number, episode_number, name, air_date)
                         VALUES (?, ?, ?, ?, ?)",
                        [$show->id, $episode->season, $episode->episode, $episode->name, $episode->airDate],
                    );
                }
            }

            $this->db->query(
                "INSERT INTO {$this->t('expected_shows')} (show_id, checked_at, next_check_at) VALUES (?, ?, ?)
                 ON CONFLICT (show_id) DO UPDATE SET checked_at = excluded.checked_at, next_check_at = excluded.next_check_at",
                [$show->id, $now, $nextCheck],
            );
            $stored = true;
        }

        $this->db->transComplete();

        return $stored && $this->db->transStatus();
    }

    /** Forgets what is stored of a show, when its TMDB data goes. */
    public function forget(int $showId): void
    {
        $this->db->query("DELETE FROM {$this->t('expected_episodes')} WHERE show_id = ?", [$showId]);
        $this->db->query("DELETE FROM {$this->t('expected_shows')} WHERE show_id = ?", [$showId]);
    }

    /**
     * Episodes without a present file, with the show they belong to: those that aired in a
     * season that has a file or since `$recentSince`, and every one that has not aired or has no
     * date. Specials are left out.
     *
     * @return list<array{show_id: int, name: string, year: int|null, season: int, episode: int, title: string, air_date: string|null}>
     */
    public function lacking(string $today, string $recentSince): array
    {
        $titles = $this->t('titles');
        $files  = $this->t('title_files');
        $media  = $this->t('media_files');
        $season = "SELECT 1 FROM {$titles} AS se JOIN {$titles} AS ep ON ep.parent_id = se.id
                   JOIN {$files} AS f ON f.title_id = ep.id JOIN {$media} AS m ON m.id = f.media_file_id
                   WHERE se.parent_id = x.show_id AND se.season_number = x.season_number AND m.status = 'present'";

        $rows = $this->rows(
            "SELECT sh.id AS show_id, sh.name, sh.year, x.season_number, x.episode_number, x.name AS title, x.air_date
             FROM {$this->t('expected_episodes')} AS x
             JOIN {$titles} AS sh ON sh.id = x.show_id AND sh.kind = 'show' AND sh.metadata_status = 'matched'
             JOIN {$this->t('libraries')} AS l ON l.id = sh.library_id AND l.enabled = 1
             WHERE x.season_number > 0
               AND {$this->hasFile('sh.id')}
               AND NOT EXISTS ({$season} AND ep.episode_number = x.episode_number)
               AND (x.air_date IS NULL OR x.air_date > ? OR x.air_date >= ? OR EXISTS ({$season}))
             ORDER BY sh.sort_name, sh.id, x.season_number, x.episode_number",
            [$today, $recentSince],
        );

        return array_map(static fn (array $r): array => [
            'show_id'  => (int) $r['show_id'],
            'name'     => (string) $r['name'],
            'year'     => $r['year'] === null ? null : (int) $r['year'],
            'season'   => (int) $r['season_number'],
            'episode'  => (int) $r['episode_number'],
            'title'    => (string) $r['title'],
            'air_date' => $r['air_date'] === null ? null : (string) $r['air_date'],
        ], $rows);
    }

    /**
     * @param list<int> $listed
     *
     * @return list<int> stored seasons that TMDB no longer lists
     */
    private function unlisted(ExpectedShow $show, array $listed): array
    {
        return array_values(array_diff(array_keys($show->seasons), $listed));
    }

    /** @param list<int> $numbers */
    private function forgetSeasons(int $showId, array $numbers): void
    {
        foreach (array_unique($numbers) as $number) {
            $this->db->query(
                "DELETE FROM {$this->t('expected_episodes')} WHERE show_id = ? AND season_number = ?",
                [$showId, $number],
            );
        }
    }

    /** Whether the show has any episode with a present file. */
    /**
     * Episodes that air between two days, both included, of matched shows in enabled
     * libraries that hold a file; specials are left out.
     *
     * @return list<array{show_id: int, season: int, episode: int, title: string, air_date: string}>
     */
    public function airing(string $from, string $to): array
    {
        $rows = $this->rows(
            "SELECT x.show_id, x.season_number, x.episode_number, x.name, x.air_date
             FROM {$this->t('expected_episodes')} AS x
             JOIN {$this->t('titles')} AS sh ON sh.id = x.show_id AND sh.kind = 'show' AND sh.metadata_status = 'matched'
             JOIN {$this->t('libraries')} AS l ON l.id = sh.library_id AND l.enabled = 1
             WHERE x.season_number > 0 AND x.air_date >= ? AND x.air_date <= ?
               AND {$this->hasFile('sh.id')}
             ORDER BY x.air_date, sh.sort_name, sh.id, x.season_number, x.episode_number",
            [$from, $to],
        );

        return array_map(static fn (array $r): array => [
            'show_id'  => (int) $r['show_id'],
            'season'   => (int) $r['season_number'],
            'episode'  => (int) $r['episode_number'],
            'title'    => (string) $r['name'],
            'air_date' => (string) $r['air_date'],
        ], $rows);
    }

    private function hasFile(string $show): string
    {
        return "EXISTS (SELECT 1 FROM {$this->t('titles')} AS se
                        JOIN {$this->t('titles')} AS ep ON ep.parent_id = se.id
                        JOIN {$this->t('title_files')} AS f ON f.title_id = ep.id
                        JOIN {$this->t('media_files')} AS m ON m.id = f.media_file_id
                        WHERE se.parent_id = {$show} AND m.status = 'present')";
    }

    private function t(string $name): string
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
}
