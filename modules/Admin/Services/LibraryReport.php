<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * What looks wrong in the catalog: files that are the same file twice, files that could not be
 * read and episodes missing between others. It only reports; nothing is removed or changed.
 */
final class LibraryReport
{
    private const LIMIT = 100;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /** @return list<list<string>> Groups of files with the same size and content fingerprint. */
    public function duplicates(): array
    {
        $files   = $this->db->prefixTable('media_files');
        $folders = $this->db->prefixTable('library_folders');
        $rows    = $this->db->query(
            "SELECT f.fingerprint, fo.root_key, f.relative_path FROM {$files} AS f
             JOIN {$folders} AS fo ON fo.id = f.library_folder_id
             WHERE f.status = 'present' AND f.fingerprint IS NOT NULL AND f.fingerprint IN (
                 SELECT fingerprint FROM {$files} WHERE status = 'present' AND fingerprint IS NOT NULL
                 GROUP BY fingerprint HAVING count(*) > 1)
             ORDER BY f.fingerprint, fo.root_key, f.relative_path
             LIMIT ?",
            [self::LIMIT],
        )->getResultArray();

        $groups = [];

        foreach ($rows as $row) {
            $groups[(string) $row['fingerprint']][] = $row['root_key'] . ':' . $row['relative_path'];
        }

        return array_values($groups);
    }

    /** @return list<array{file: string, error: string}> */
    public function unreadable(): array
    {
        $files   = $this->db->prefixTable('media_files');
        $folders = $this->db->prefixTable('library_folders');
        $rows    = $this->db->query(
            "SELECT fo.root_key, f.relative_path, f.last_error FROM {$files} AS f
             JOIN {$folders} AS fo ON fo.id = f.library_folder_id
             WHERE f.status = 'error' ORDER BY fo.root_key, f.relative_path LIMIT ?",
            [self::LIMIT],
        )->getResultArray();

        return array_map(static fn (array $r): array => [
            'file'  => $r['root_key'] . ':' . $r['relative_path'],
            'error' => mb_substr((string) ($r['last_error'] ?? ''), 0, 200),
        ], $rows);
    }

    /** @return list<array{show: string, season: int, missing: list<int>}> Gaps between the first and the last episode of a season that has files. */
    public function missingEpisodes(): array
    {
        $titles = $this->db->prefixTable('titles');
        $links  = $this->db->prefixTable('title_files');
        $files  = $this->db->prefixTable('media_files');
        $rows   = $this->db->query(
            "SELECT sh.id AS show_id, sh.name AS show_name, e.season_number, e.episode_number
             FROM {$titles} AS e
             JOIN {$titles} AS se ON se.id = e.parent_id
             JOIN {$titles} AS sh ON sh.id = se.parent_id
             WHERE e.kind = 'episode' AND e.season_number > 0 AND e.episode_number IS NOT NULL
               AND EXISTS (SELECT 1 FROM {$links} AS l JOIN {$files} AS f ON f.id = l.media_file_id WHERE l.title_id = e.id AND f.status = 'present')
             ORDER BY sh.name, e.season_number, e.episode_number",
        )->getResultArray();

        $seasons = [];

        foreach ($rows as $row) {
            $seasons[$row['show_id'] . ':' . $row['season_number']]['show']    = (string) $row['show_name'];
            $seasons[$row['show_id'] . ':' . $row['season_number']]['season']  = (int) $row['season_number'];
            $seasons[$row['show_id'] . ':' . $row['season_number']]['have'][(int) $row['episode_number']] = true;
        }

        $report = [];

        foreach ($seasons as $season) {
            $numbers = array_keys($season['have']);
            $missing = [];

            for ($n = min($numbers); $n <= max($numbers); $n++) {
                if (! isset($season['have'][$n])) {
                    $missing[] = $n;
                }
            }

            if ($missing !== []) {
                $report[] = ['show' => $season['show'], 'season' => $season['season'], 'missing' => array_slice($missing, 0, 40)];
            }

            if (count($report) >= self::LIMIT) {
                break;
            }
        }

        return $report;
    }
}
