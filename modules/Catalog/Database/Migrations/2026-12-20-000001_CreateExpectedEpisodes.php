<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What TMDB says a show has, so that the administrator can see which aired episodes have no file
 * (ADM-06). Nothing here refers to a media file; a title's own rows stay untouched. Times are
 * UTC, dates `YYYY-MM-DD`. The rows of a show go with it, and with the TMDB data of its title.
 */
final class CreateExpectedEpisodes extends Migration
{
    public function up(): void
    {
        $this->db->query(
            'CREATE TABLE expected_shows (
                show_id INTEGER PRIMARY KEY REFERENCES titles (id) ON DELETE CASCADE,
                checked_at TEXT NOT NULL,
                next_check_at TEXT NOT NULL
            )',
        );
        $this->db->query('CREATE INDEX expected_shows_due ON expected_shows (next_check_at)');
        $this->db->query(
            "CREATE TABLE expected_episodes (
                show_id INTEGER NOT NULL REFERENCES titles (id) ON DELETE CASCADE,
                season_number INTEGER NOT NULL,
                episode_number INTEGER NOT NULL,
                name TEXT NOT NULL DEFAULT '',
                air_date TEXT,
                PRIMARY KEY (show_id, season_number, episode_number)
            )",
        );
        $this->db->query('CREATE INDEX expected_episodes_air ON expected_episodes (air_date)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE expected_episodes');
        $this->db->query('DROP TABLE expected_shows');
    }
}
