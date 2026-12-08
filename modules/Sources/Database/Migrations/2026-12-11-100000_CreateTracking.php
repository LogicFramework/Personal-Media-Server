<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Followed TV shows and the episodes expected of them (EXT-11, EXT-12; docs/DATABASE.md,
 * External sources). Status and watch state are derived when read, never stored.
 */
class CreateTracking extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Sources', false)) {
            return;
        }

        $series   = $this->db->prefixTable('tracked_series');
        $episodes = $this->db->prefixTable('tracked_episodes');
        $follows  = $this->db->prefixTable('series_follows');
        $titles   = $this->db->prefixTable('titles');
        $profiles = $this->db->prefixTable('profiles');
        $items    = $this->db->prefixTable('external_items');

        $this->db->query(<<<SQL
            CREATE TABLE {$series} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                title_id bigint REFERENCES {$titles} (id) ON DELETE SET NULL,
                name text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 200),
                search_name text NOT NULL,
                tmdb_id integer,
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        $this->db->query("CREATE UNIQUE INDEX {$series}_title ON {$series} (title_id) WHERE title_id IS NOT NULL");
        $this->db->query("CREATE INDEX {$series}_search ON {$series} (search_name)");

        $this->db->query(<<<SQL
            CREATE TABLE {$episodes} (
                series_id bigint NOT NULL REFERENCES {$series} (id) ON DELETE CASCADE,
                season_number integer NOT NULL CHECK (season_number >= 0),
                episode_number integer NOT NULL CHECK (episode_number >= 0),
                air_date date,
                published_at timestamptz,
                title_id bigint REFERENCES {$titles} (id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (series_id, season_number, episode_number)
            )
            SQL);

        $this->db->query(<<<SQL
            CREATE TABLE {$follows} (
                profile_id bigint NOT NULL REFERENCES {$profiles} (id) ON DELETE CASCADE,
                series_id bigint NOT NULL REFERENCES {$series} (id) ON DELETE CASCADE,
                include_specials boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (profile_id, series_id)
            )
            SQL);
        $this->db->query("CREATE INDEX {$follows}_series ON {$follows} (series_id)");

        $this->db->query("ALTER TABLE {$items} ADD CONSTRAINT {$items}_series FOREIGN KEY (series_id) REFERENCES {$series} (id) ON DELETE SET NULL");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Sources', false)) {
            return;
        }

        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('external_items') . ' DROP CONSTRAINT IF EXISTS ' . $this->db->prefixTable('external_items') . '_series');

        foreach (['series_follows', 'tracked_episodes', 'tracked_series'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($table));
        }
    }
}
