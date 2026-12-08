<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Playback progress and watch history of profiles (docs/DATABASE.md, Activity).
 * Rows go only with their profile or title. A media file that is missing or
 * purged never takes them along (LIB-05, LIB-06).
 */
class CreateActivityTables extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Activity', true)) {
            return;
        }

        $progress = $this->db->prefixTable('playback_progress');
        $history  = $this->db->prefixTable('watch_history');
        $profiles = $this->db->prefixTable('profiles');
        $titles   = $this->db->prefixTable('titles');
        $files    = $this->db->prefixTable('media_files');

        $this->db->query(<<<SQL
            CREATE TABLE {$progress} (
                profile_id bigint NOT NULL REFERENCES {$profiles} (id) ON DELETE CASCADE,
                title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                media_file_id bigint REFERENCES {$files} (id) ON DELETE SET NULL,
                position_ms bigint NOT NULL CHECK (position_ms >= 0),
                duration_ms bigint CHECK (duration_ms > 0),
                state text NOT NULL CHECK (state IN ('partial', 'watched')),
                play_count integer NOT NULL DEFAULT 0 CHECK (play_count >= 0),
                last_played_at timestamptz NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (profile_id, title_id)
            )
            SQL);
        $this->db->query("CREATE INDEX {$progress}_recent ON {$progress} (profile_id, last_played_at DESC)");
        $this->db->query("CREATE INDEX {$progress}_title ON {$progress} (title_id)");
        $this->db->query("CREATE INDEX {$progress}_file ON {$progress} (media_file_id)");

        $this->db->query(<<<SQL
            CREATE TABLE {$history} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                profile_id bigint NOT NULL REFERENCES {$profiles} (id) ON DELETE CASCADE,
                title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                started_at timestamptz NOT NULL,
                ended_at timestamptz NOT NULL,
                completed boolean NOT NULL DEFAULT false,
                target text NOT NULL CHECK (target IN ('browser', 'cast'))
            )
            SQL);
        $this->db->query("CREATE INDEX {$history}_recent ON {$history} (profile_id, ended_at DESC, id DESC)");
        $this->db->query("CREATE INDEX {$history}_viewing ON {$history} (profile_id, title_id, ended_at DESC)");
        $this->db->query("CREATE INDEX {$history}_title ON {$history} (title_id)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Activity', true)) {
            return;
        }

        $this->forge->dropTable('watch_history');
        $this->forge->dropTable('playback_progress');
    }
}
