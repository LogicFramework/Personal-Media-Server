<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Titles and the files that play them (docs/DATABASE.md). The columns filled by
 * TMDB arrive with it, the search index with search.
 */
class CreateCatalogTables extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Catalog', true)) {
            return;
        }

        $titles     = $this->db->prefixTable('titles');
        $titleFiles = $this->db->prefixTable('title_files');
        $libraries  = $this->db->prefixTable('libraries');
        $files      = $this->db->prefixTable('media_files');

        $this->db->query(<<<SQL
            CREATE TABLE {$titles} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                kind text NOT NULL CHECK (kind IN ('movie', 'show', 'season', 'episode')),
                parent_id bigint REFERENCES {$titles} (id) ON DELETE CASCADE,
                library_id bigint REFERENCES {$libraries} (id) ON DELETE CASCADE,
                match_key text,
                name text NOT NULL,
                sort_name text NOT NULL,
                search_name text NOT NULL,
                season_number integer CHECK (season_number >= 0),
                episode_number integer CHECK (episode_number >= 0),
                year smallint,
                match_locked boolean NOT NULL DEFAULT false,
                added_at timestamptz NOT NULL DEFAULT now(),
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (CASE kind
                    WHEN 'season' THEN parent_id IS NOT NULL AND library_id IS NULL
                        AND season_number IS NOT NULL AND episode_number IS NULL
                    WHEN 'episode' THEN parent_id IS NOT NULL AND library_id IS NULL
                        AND season_number IS NOT NULL AND episode_number IS NOT NULL
                    ELSE parent_id IS NULL AND library_id IS NOT NULL
                        AND season_number IS NULL AND episode_number IS NULL AND name <> ''
                END)
            )
            SQL);
        // One movie or show per recognized name and year in a library.
        $this->db->query(
            "CREATE UNIQUE INDEX {$titles}_match ON {$titles} (library_id, kind, match_key, COALESCE(year, 0))
             WHERE match_key IS NOT NULL",
        );
        $this->db->query("CREATE UNIQUE INDEX {$titles}_season ON {$titles} (parent_id, season_number) WHERE kind = 'season'");
        $this->db->query("CREATE UNIQUE INDEX {$titles}_episode ON {$titles} (parent_id, episode_number) WHERE kind = 'episode'");
        $this->db->query("CREATE INDEX {$titles}_parent ON {$titles} (parent_id)");
        $this->db->query("CREATE INDEX {$titles}_sort ON {$titles} (kind, sort_name)");
        $this->db->query("CREATE INDEX {$titles}_added ON {$titles} (kind, added_at)");

        $this->db->query(<<<SQL
            CREATE TABLE {$titleFiles} (
                title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                media_file_id bigint NOT NULL REFERENCES {$files} (id) ON DELETE CASCADE,
                part_number smallint NOT NULL DEFAULT 1 CHECK (part_number >= 1),
                version_label text,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (title_id, media_file_id)
            )
            SQL);
        $this->db->query("CREATE INDEX {$titleFiles}_file ON {$titleFiles} (media_file_id)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Catalog', true)) {
            return;
        }

        $this->forge->dropTable('title_files');
        $this->forge->dropTable('titles');
    }
}
