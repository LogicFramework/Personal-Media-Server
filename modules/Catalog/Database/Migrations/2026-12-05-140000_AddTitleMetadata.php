<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * The columns that metadata fills (docs/DATABASE.md). `recognized_name` keeps
 * the name from the file, which discarding provider content has to restore.
 */
class AddTitleMetadata extends Migration
{
    private const COLUMNS = [
        'recognized_name', 'original_name', 'release_date', 'runtime_ms', 'overview', 'rating', 'content_rating',
        'tmdb_id', 'locked_fields', 'metadata_status', 'metadata_attempted_at', 'metadata_fetched_at',
    ];

    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Catalog', false)) {
            return;
        }

        $titles = $this->db->prefixTable('titles');

        $this->db->query(<<<SQL
            ALTER TABLE {$titles}
                ADD COLUMN recognized_name text NOT NULL DEFAULT '',
                ADD COLUMN original_name text,
                ADD COLUMN release_date date,
                ADD COLUMN runtime_ms bigint CHECK (runtime_ms > 0),
                ADD COLUMN overview text,
                ADD COLUMN rating numeric(3,1),
                ADD COLUMN content_rating text,
                ADD COLUMN tmdb_id integer,
                ADD COLUMN locked_fields jsonb NOT NULL DEFAULT '[]'::jsonb,
                ADD COLUMN metadata_status text NOT NULL DEFAULT 'pending'
                    CHECK (metadata_status IN ('pending', 'matched', 'review', 'none', 'failed')),
                ADD COLUMN metadata_attempted_at timestamptz,
                ADD COLUMN metadata_fetched_at timestamptz
            SQL);
        $this->db->query("UPDATE {$titles} SET recognized_name = name");
        // One movie or show per TMDB record in a library.
        $this->db->query(
            "CREATE UNIQUE INDEX {$titles}_tmdb ON {$titles} (library_id, kind, tmdb_id)
             WHERE tmdb_id IS NOT NULL AND kind IN ('movie', 'show')",
        );
        $this->db->query("CREATE INDEX {$titles}_metadata ON {$titles} (metadata_status) WHERE kind IN ('movie', 'show')");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Catalog', false)) {
            return;
        }

        $titles = $this->db->prefixTable('titles');
        $this->db->query("DROP INDEX {$titles}_tmdb");
        $this->db->query("DROP INDEX {$titles}_metadata");
        $this->forge->dropColumn('titles', self::COLUMNS);
    }
}
