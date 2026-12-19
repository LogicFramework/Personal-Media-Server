<?php

declare(strict_types=1);

namespace Modules\Admin\Services;

use App\Database\Dialect;
use CodeIgniter\Database\BaseConnection;

/**
 * Who watched what and when, and simple figures for the last weeks. Read-only; an administrator
 * asks for it (the pages check). Watching time is the span of each viewing, so a paused player
 * counts as watching: it is a guide, not a meter.
 */
final class ViewingReport
{
    public const PER_PAGE = 50;

    public function __construct(private readonly BaseConnection $db)
    {
    }

    /**
     * @return array{rows: list<array{username: string, title: string, kind: string, season: ?int, episode: ?int, startedAt: int, endedAt: int, completed: bool, target: string}>, total: int}
     */
    public function history(?int $userId, int $page): array
    {
        $e        = Dialect::of($this->db);
        $history  = $this->db->prefixTable('watch_history');
        $profiles = $this->db->prefixTable('profiles');
        $users    = $this->db->prefixTable(config('Auth')->tables['users']);
        $titles   = $this->db->prefixTable('titles');
        $where    = $userId === null ? '' : 'WHERE p.user_id = ' . (int) $userId;

        $total = (int) ($this->db->query("SELECT count(*) AS n FROM {$history} AS h JOIN {$profiles} AS p ON p.id = h.profile_id {$where}")->getRowArray()['n'] ?? 0);
        $rows  = $this->db->query(
            "SELECT u.username, t.kind, t.name, t.season_number, t.episode_number, sh.name AS show_name,
                    h.top_kind, h.top_name, h.season_number AS kept_season, h.episode_number AS kept_episode,
                    {$e->epoch('h.started_at')} AS started_at, {$e->epoch('h.ended_at')} AS ended_at, h.completed, h.target
             FROM {$history} AS h
             JOIN {$profiles} AS p ON p.id = h.profile_id
             JOIN {$users} AS u ON u.id = p.user_id
             LEFT JOIN {$titles} AS t ON t.id = h.title_id
             LEFT JOIN {$titles} AS se ON se.id = t.parent_id AND t.kind = 'episode'
             LEFT JOIN {$titles} AS sh ON sh.id = se.parent_id
             {$where}
             ORDER BY h.ended_at DESC, h.id DESC
             LIMIT ? OFFSET ?",
            [self::PER_PAGE, max(0, $page - 1) * self::PER_PAGE],
        )->getResultArray();

        return [
            'total' => $total,
            'rows'  => array_map(static fn (array $r): array => $r['kind'] === null ? self::kept($r) : [
                'username'  => (string) $r['username'],
                'title'     => $r['show_name'] !== null && $r['show_name'] !== '' ? (string) $r['show_name'] : (string) $r['name'],
                'kind'      => (string) $r['kind'],
                'season'    => $r['kind'] === 'episode' ? (int) $r['season_number'] : null,
                'episode'   => $r['kind'] === 'episode' ? (int) $r['episode_number'] : null,
                'startedAt' => (int) $r['started_at'],
                'endedAt'   => (int) $r['ended_at'],
                'completed' => (bool) $r['completed'],
                'target'    => (string) $r['target'],
            ], $rows),
        ];
    }

    /**
     * @return array{members: list<array{userId: int, username: string, viewings: int, seconds: int, lastAt: ?int}>, titles: list<array{title: string, viewers: int, viewings: int}>}
     */
    public function summary(int $days = 30): array
    {
        $e        = Dialect::of($this->db);
        $history  = $this->db->prefixTable('watch_history');
        $profiles = $this->db->prefixTable('profiles');
        $users    = $this->db->prefixTable(config('Auth')->tables['users']);
        $titles   = $this->db->prefixTable('titles');
        $since    = gmdate('Y-m-d H:i:sP', time() - $days * 86400);

        $members = $this->db->query(
            "SELECT u.id AS user_id, u.username,
                    count(h.id) AS viewings,
                    COALESCE(sum({$e->epoch('h.ended_at')} - {$e->epoch('h.started_at')}), 0) AS seconds,
                    max({$e->epoch('h.ended_at')}) AS last_at
             FROM {$users} AS u
             LEFT JOIN {$profiles} AS p ON p.user_id = u.id
             LEFT JOIN {$history} AS h ON h.profile_id = p.id AND h.ended_at >= ?
             GROUP BY u.id, u.username
             ORDER BY viewings DESC, u.username",
            [$since],
        )->getResultArray();

        // A show counts once for all its episodes: what people recognise is the series.
        $top = $this->db->query(
            "SELECT CASE WHEN t.id IS NULL THEN h.top_name ELSE COALESCE(sh.name, t.name) END AS title,
                    count(DISTINCT p.user_id) AS viewers, count(h.id) AS viewings
             FROM {$history} AS h
             JOIN {$profiles} AS p ON p.id = h.profile_id
             LEFT JOIN {$titles} AS t ON t.id = h.title_id
             LEFT JOIN {$titles} AS se ON se.id = t.parent_id AND t.kind = 'episode'
             LEFT JOIN {$titles} AS sh ON sh.id = se.parent_id
             WHERE h.ended_at >= ? AND (t.id IS NOT NULL OR h.top_id IS NOT NULL)
             GROUP BY CASE WHEN t.id IS NULL THEN h.top_id ELSE COALESCE(sh.id, t.id) END
             ORDER BY viewings DESC, title
             LIMIT 10",
            [$since],
        )->getResultArray();

        return [
            'members' => array_map(static fn (array $r): array => [
                'userId'   => (int) $r['user_id'],
                'username' => (string) $r['username'],
                'viewings' => (int) $r['viewings'],
                'seconds'  => max(0, (int) $r['seconds']),
                'lastAt'   => $r['last_at'] === null ? null : (int) $r['last_at'],
            ], $members),
            'titles'  => array_map(static fn (array $r): array => [
                'title'    => (string) $r['title'],
                'viewers'  => (int) $r['viewers'],
                'viewings' => (int) $r['viewings'],
            ], $top),
        ];
    }

    /**
     * A viewing of a deleted title, from the names it kept.
     *
     * @param array<string, mixed> $r
     *
     * @return array{username: string, title: string, kind: string, season: ?int, episode: ?int, startedAt: int, endedAt: int, completed: bool, target: string}
     */
    private static function kept(array $r): array
    {
        $episode  = $r['top_kind'] === 'show';
        $numbered = $episode && $r['kept_season'] !== null && $r['kept_episode'] !== null;

        return [
            'username'  => (string) $r['username'],
            'title'     => (string) ($r['top_name'] ?? ''),
            'kind'      => $episode ? 'episode' : (string) ($r['top_kind'] ?? 'movie'),
            'season'    => $numbered ? (int) $r['kept_season'] : null,
            'episode'   => $numbered ? (int) $r['kept_episode'] : null,
            'startedAt' => (int) $r['started_at'],
            'endedAt'   => (int) $r['ended_at'],
            'completed' => (bool) $r['completed'],
            'target'    => (string) $r['target'],
        ];
    }
}
