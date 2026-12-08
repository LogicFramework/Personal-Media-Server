<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Favorites and watchlist of profiles (ACT-02; docs/DATABASE.md, Activity).
 * Like all activity, rows go only with their profile or title.
 */
class CreateProfileLists extends Migration
{
    private const TABLES = ['favorites', 'watchlist_items'];

    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Activity', false)) {
            return;
        }

        $profiles = $this->db->prefixTable('profiles');
        $titles   = $this->db->prefixTable('titles');

        foreach (self::TABLES as $name) {
            $table = $this->db->prefixTable($name);

            $this->db->query(<<<SQL
                CREATE TABLE {$table} (
                    profile_id bigint NOT NULL REFERENCES {$profiles} (id) ON DELETE CASCADE,
                    title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                    created_at timestamptz NOT NULL DEFAULT now(),
                    PRIMARY KEY (profile_id, title_id)
                )
                SQL);
            $this->db->query("CREATE INDEX {$table}_title ON {$table} (title_id)");
        }
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Activity', false)) {
            return;
        }

        foreach (self::TABLES as $table) {
            $this->forge->dropTable($table);
        }
    }
}
