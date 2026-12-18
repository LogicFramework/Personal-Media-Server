<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * How much disk the files of each movie and show take, and how many profiles watched all of it,
 * so that the administrator can decide what to remove by hand. It only reports: nothing is deleted.
 */
final class StorageReport
{
    public const LIMIT = 100;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * The movies and shows with the largest present files, largest first.
     *
     * @param bool $watchedByAll only those every profile watched to the end
     *
     * @return array{
     *     titles: list<array{id: int, kind: string, name: string, year: int|null, library: string, bytes: int, files: int, watchedBy: int}>,
     *     profiles: int,
     *     bytes: int
     * } bytes is of every present file
     */
    public function titles(bool $watchedByAll = false): array
    {
        $titles   = $this->db->prefixTable('titles');
        $links    = $this->db->prefixTable('title_files');
        $media    = $this->db->prefixTable('media_files');
        $profiles = (int) ($this->db->query('SELECT count(*) AS n FROM ' . $this->db->prefixTable('profiles'))->getRowArray()['n'] ?? 0);
        $total    = (int) ($this->db->query("SELECT COALESCE(sum(size_bytes), 0) AS n FROM {$media} WHERE status = 'present'")->getRowArray()['n'] ?? 0);

        // Each present file once per movie or show, and the movie or episode it belongs to.
        $owned = "SELECT DISTINCT COALESCE(sh.id, t.id) AS top_id, t.id AS item_id, m.id AS file_id, m.size_bytes
                  FROM {$links} AS f
                  JOIN {$media} AS m ON m.id = f.media_file_id AND m.status = 'present'
                  JOIN {$titles} AS t ON t.id = f.title_id AND t.kind IN ('movie', 'episode')
                  LEFT JOIN {$titles} AS se ON se.id = t.parent_id AND t.kind = 'episode'
                  LEFT JOIN {$titles} AS sh ON sh.id = se.parent_id";

        $rows = $this->db->query(
            "SELECT o.top_id, top.kind, top.name, top.year, l.name AS library,
                    sum(o.size_bytes) AS bytes, count(DISTINCT o.file_id) AS files
             FROM (SELECT DISTINCT top_id, file_id, size_bytes FROM ({$owned}) AS x) AS o
             JOIN {$titles} AS top ON top.id = o.top_id
             JOIN {$this->db->prefixTable('libraries')} AS l ON l.id = top.library_id
             GROUP BY o.top_id, top.kind, top.name, top.year, l.name
             ORDER BY bytes DESC, top.name",
        )->getResultArray();

        // A profile watched a title when it watched every movie or episode of it that has a file.
        $watched = $this->db->query(
            "SELECT o.top_id, p.profile_id, count(DISTINCT o.item_id) AS seen, (
                    SELECT count(DISTINCT x.item_id) FROM ({$owned}) AS x WHERE x.top_id = o.top_id
                ) AS items
             FROM ({$owned}) AS o
             JOIN {$this->db->prefixTable('playback_progress')} AS p ON p.title_id = o.item_id AND p.state = 'watched'
             GROUP BY o.top_id, p.profile_id",
        )->getResultArray();

        $by = [];

        foreach ($watched as $row) {
            if ((int) $row['seen'] >= (int) $row['items']) {
                $by[(int) $row['top_id']] = ($by[(int) $row['top_id']] ?? 0) + 1;
            }
        }

        $list = [];

        foreach ($rows as $row) {
            $id    = (int) $row['top_id'];
            $count = $by[$id] ?? 0;

            if ($watchedByAll && ($profiles === 0 || $count < $profiles)) {
                continue;
            }

            $list[] = [
                'id'        => $id,
                'kind'      => (string) $row['kind'],
                'name'      => (string) $row['name'],
                'year'      => $row['year'] === null ? null : (int) $row['year'],
                'library'   => (string) $row['library'],
                'bytes'     => (int) $row['bytes'],
                'files'     => (int) $row['files'],
                'watchedBy' => $count,
            ];

            if (count($list) >= self::LIMIT) {
                break;
            }
        }

        return ['titles' => $list, 'profiles' => $profiles, 'bytes' => $total];
    }
}
