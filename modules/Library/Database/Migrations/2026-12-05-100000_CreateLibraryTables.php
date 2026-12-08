<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Libraries, folders, media files, streams, subtitles and scan runs (docs/DATABASE.md).
 */
class CreateLibraryTables extends Migration
{
    private const TABLES = ['scan_runs', 'subtitles', 'media_streams', 'media_files', 'library_folders', 'libraries'];

    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Library', true)) {
            return;
        }

        $libraries = $this->db->prefixTable('libraries');
        $folders   = $this->db->prefixTable('library_folders');
        $files     = $this->db->prefixTable('media_files');
        $streams   = $this->db->prefixTable('media_streams');
        $subtitles = $this->db->prefixTable('subtitles');
        $runs      = $this->db->prefixTable('scan_runs');

        $this->db->query(<<<SQL
            CREATE TABLE {$libraries} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                name text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 100),
                kind text NOT NULL CHECK (kind IN ('movies', 'shows')),
                enabled boolean NOT NULL DEFAULT true,
                scan_interval_minutes integer CHECK (scan_interval_minutes >= 5),
                last_scanned_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        $this->db->query("CREATE UNIQUE INDEX {$libraries}_name ON {$libraries} (lower(name))");

        $this->db->query(<<<SQL
            CREATE TABLE {$folders} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                library_id bigint NOT NULL REFERENCES {$libraries} (id) ON DELETE CASCADE,
                root_key text NOT NULL,
                relative_path text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (root_key, relative_path)
            )
            SQL);
        $this->db->query("CREATE INDEX {$folders}_library ON {$folders} (library_id)");

        // RESTRICT: a folder with files cannot disappear by accident (LIB-05/06).
        $this->db->query(<<<SQL
            CREATE TABLE {$files} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                library_folder_id bigint NOT NULL REFERENCES {$folders} (id) ON DELETE RESTRICT,
                relative_path text NOT NULL,
                size_bytes bigint NOT NULL,
                modified_at timestamptz NOT NULL,
                fingerprint text,
                container text,
                duration_ms bigint,
                bitrate bigint,
                status text NOT NULL DEFAULT 'present' CHECK (status IN ('present', 'missing', 'error')),
                missing_since timestamptz,
                probed_at timestamptz,
                parsed jsonb,
                match_status text NOT NULL DEFAULT 'pending'
                    CHECK (match_status IN ('pending', 'matched', 'review', 'manual', 'ignored')),
                match_confidence real,
                last_error text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (library_folder_id, relative_path),
                CHECK ((status = 'missing') = (missing_since IS NOT NULL))
            )
            SQL);
        $this->db->query("CREATE INDEX {$files}_fingerprint ON {$files} (fingerprint)");
        $this->db->query("CREATE INDEX {$files}_match_status ON {$files} (match_status)");

        $this->db->query(<<<SQL
            CREATE TABLE {$streams} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                media_file_id bigint NOT NULL REFERENCES {$files} (id) ON DELETE CASCADE,
                stream_index integer NOT NULL,
                kind text NOT NULL CHECK (kind IN ('video', 'audio', 'subtitle')),
                codec text NOT NULL,
                profile text,
                level integer,
                width integer,
                height integer,
                bit_depth smallint,
                frame_rate real,
                hdr_format text CHECK (hdr_format IN ('hdr10', 'hlg', 'dolby_vision')),
                channels smallint,
                language text,
                label text,
                is_default boolean NOT NULL DEFAULT false,
                is_forced boolean NOT NULL DEFAULT false,
                UNIQUE (media_file_id, stream_index)
            )
            SQL);

        $this->db->query(<<<SQL
            CREATE TABLE {$subtitles} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                media_file_id bigint NOT NULL REFERENCES {$files} (id) ON DELETE CASCADE,
                source text NOT NULL CHECK (source IN ('embedded', 'external')),
                stream_index integer,
                relative_path text,
                format text NOT NULL,
                is_text boolean,
                language text,
                is_forced boolean NOT NULL DEFAULT false,
                is_sdh boolean NOT NULL DEFAULT false,
                cache_status text NOT NULL DEFAULT 'none' CHECK (cache_status IN ('none', 'pending', 'ready', 'failed')),
                cache_name text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CHECK (
                    (source = 'embedded' AND stream_index IS NOT NULL AND relative_path IS NULL)
                    OR (source = 'external' AND stream_index IS NULL AND relative_path IS NOT NULL)
                )
            )
            SQL);
        $this->db->query("CREATE UNIQUE INDEX {$subtitles}_stream ON {$subtitles} (media_file_id, stream_index) WHERE source = 'embedded'");
        $this->db->query("CREATE UNIQUE INDEX {$subtitles}_path ON {$subtitles} (media_file_id, relative_path) WHERE source = 'external'");

        $this->db->query(<<<SQL
            CREATE TABLE {$runs} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                library_id bigint NOT NULL REFERENCES {$libraries} (id) ON DELETE CASCADE,
                kind text NOT NULL CHECK (kind IN ('full', 'incremental')),
                status text NOT NULL DEFAULT 'running'
                    CHECK (status IN ('running', 'completed', 'incomplete', 'failed', 'cancelled')),
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz,
                files_seen integer NOT NULL DEFAULT 0,
                files_added integer NOT NULL DEFAULT 0,
                files_changed integer NOT NULL DEFAULT 0,
                files_moved integer NOT NULL DEFAULT 0,
                files_missing integer NOT NULL DEFAULT 0,
                errors integer NOT NULL DEFAULT 0,
                message text
            )
            SQL);
        $this->db->query("CREATE INDEX {$runs}_library ON {$runs} (library_id, started_at DESC)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Library', true)) {
            return;
        }

        foreach (self::TABLES as $table) {
            $this->forge->dropTable($table);
        }
    }
}
