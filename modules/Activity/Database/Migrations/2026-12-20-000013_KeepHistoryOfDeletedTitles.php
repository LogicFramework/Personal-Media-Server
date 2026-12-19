<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * Viewings outlive the title they were of, so that the statistics still count them after a
 * library is deleted. Each viewing keeps the movie or show it counts for (`top_id`, `top_kind`,
 * `top_name`) and, for an episode, its numbers; deleting the title only clears `title_id`. A
 * trigger writes the names as they were at the moment of deletion.
 */
final class KeepHistoryOfDeletedTitles extends Migration
{
    private const KEPT = "CREATE TABLE watch_history_rebuilt (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        profile_id INTEGER NOT NULL,
        title_id INTEGER,
        started_at TEXT NOT NULL,
        ended_at TEXT NOT NULL,
        completed INTEGER NOT NULL DEFAULT 0 CHECK (completed IN (0, 1)),
        target TEXT NOT NULL,
        top_id INTEGER,
        top_kind TEXT,
        top_name TEXT,
        season_number INTEGER,
        episode_number INTEGER,
        CONSTRAINT watch_history_target_check CHECK ((target IN ('browser', 'cast'))),
        CONSTRAINT watch_history_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
        CONSTRAINT watch_history_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE SET NULL
    )";

    private const CASCADING = "CREATE TABLE watch_history_rebuilt (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        profile_id INTEGER NOT NULL,
        title_id INTEGER NOT NULL,
        started_at TEXT NOT NULL,
        ended_at TEXT NOT NULL,
        completed INTEGER NOT NULL DEFAULT 0 CHECK (completed IN (0, 1)),
        target TEXT NOT NULL,
        CONSTRAINT watch_history_target_check CHECK ((target IN ('browser', 'cast'))),
        CONSTRAINT watch_history_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
        CONSTRAINT watch_history_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
    )";

    private const COLUMNS = 'id, profile_id, title_id, started_at, ended_at, completed, target';

    public function up(): void
    {
        $this->rebuild(self::KEPT, 'INSERT INTO watch_history_rebuilt (' . self::COLUMNS . ', top_id, top_kind, top_name, season_number, episode_number)
            SELECT h.id, h.profile_id, h.title_id, h.started_at, h.ended_at, h.completed, h.target,
                   COALESCE(sh.id, t.id), COALESCE(sh.kind, t.kind), COALESCE(sh.name, t.name),
                   CASE WHEN t.kind = \'episode\' THEN t.season_number END,
                   CASE WHEN t.kind = \'episode\' THEN t.episode_number END
            FROM watch_history AS h
            LEFT JOIN titles AS t ON t.id = h.title_id
            LEFT JOIN titles AS se ON se.id = t.parent_id AND t.kind = \'episode\'
            LEFT JOIN titles AS sh ON sh.id = se.parent_id');

        $this->db->query('CREATE INDEX watch_history_top ON watch_history (top_id)');
        $this->db->query("CREATE TRIGGER titles_keep_history BEFORE DELETE ON titles
            BEGIN
                UPDATE watch_history SET top_name = OLD.name WHERE top_id = OLD.id;
                UPDATE watch_history SET season_number = OLD.season_number, episode_number = OLD.episode_number
                    WHERE title_id = OLD.id AND OLD.kind = 'episode';
            END");
    }

    public function down(): void
    {
        $this->db->query('DROP TRIGGER IF EXISTS titles_keep_history');
        $this->rebuild(self::CASCADING, 'INSERT INTO watch_history_rebuilt (' . self::COLUMNS . ')
            SELECT ' . self::COLUMNS . ' FROM watch_history WHERE title_id IS NOT NULL');
    }

    /**
     * SQLite cannot change a foreign key, so the table is rebuilt the way its documentation
     * prescribes. The ids stay, and so does the counter that gives the next one.
     */
    private function rebuild(string $create, string $copy): void
    {
        $this->db->query('PRAGMA foreign_keys = OFF');

        if ((int) ($this->db->query('PRAGMA foreign_keys')->getRow()->foreign_keys ?? 0) !== 0) {
            throw new RuntimeException('Foreign keys cannot be turned off here; run the migration outside a transaction.');
        }

        $next = (int) ($this->db->query("SELECT seq FROM sqlite_sequence WHERE name = 'watch_history'")->getRow()->seq ?? 0);

        $this->db->query('DROP TABLE IF EXISTS watch_history_rebuilt');
        $this->db->query($create);
        $this->db->query($copy);
        $this->db->query('DROP TABLE watch_history');
        $this->db->query('ALTER TABLE watch_history_rebuilt RENAME TO watch_history');
        $this->db->query("DELETE FROM sqlite_sequence WHERE name = 'watch_history'");
        $this->db->query("INSERT INTO sqlite_sequence (name, seq) VALUES ('watch_history', ?)", [$next]);
        $this->db->query('CREATE INDEX watch_history_recent ON watch_history (profile_id, ended_at DESC, id DESC)');
        $this->db->query('CREATE INDEX watch_history_title ON watch_history (title_id)');
        $this->db->query('CREATE INDEX watch_history_viewing ON watch_history (profile_id, title_id, ended_at DESC)');
        $this->db->query('CREATE INDEX watch_history_ended ON watch_history (ended_at, started_at)');
        $this->db->query('PRAGMA foreign_keys = ON');
    }
}
