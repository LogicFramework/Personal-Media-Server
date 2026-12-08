<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Sessions belong to an account, a profile and a scanned media file. Rows
 * without an owner are command-line trial grants (poc:grant).
 */
class AddOwnershipToPlaybackSessions extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Playback', false)) {
            return;
        }

        $sessions  = $this->db->prefixTable('playback_sessions');
        $users     = $this->db->prefixTable(config('Auth')->tables['users']);
        $profiles  = $this->db->prefixTable('profiles');
        $files     = $this->db->prefixTable('media_files');
        $subtitles = $this->db->prefixTable('subtitles');

        $this->db->query(<<<SQL
            ALTER TABLE {$sessions}
                ADD COLUMN user_id        integer REFERENCES {$users} (id) ON DELETE CASCADE,
                ADD COLUMN profile_id     bigint REFERENCES {$profiles} (id) ON DELETE CASCADE,
                ADD COLUMN media_file_id  bigint REFERENCES {$files} (id) ON DELETE CASCADE,
                ADD COLUMN subtitle_id    bigint REFERENCES {$subtitles} (id) ON DELETE SET NULL,
                ADD COLUMN auth_mark      text,
                ADD COLUMN audio_channels smallint,
                ADD CONSTRAINT {$sessions}_owner CHECK (num_nonnulls(user_id, profile_id, media_file_id, auth_mark) IN (0, 4))
            SQL);
        $this->db->query("CREATE INDEX {$sessions}_user ON {$sessions} (user_id)");
        $this->db->query("CREATE INDEX {$sessions}_profile ON {$sessions} (profile_id)");
        $this->db->query("CREATE INDEX {$sessions}_file ON {$sessions} (media_file_id)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Playback', false)) {
            return;
        }

        $sessions = $this->db->prefixTable('playback_sessions');

        // Without owners they would pass as command-line trial grants.
        $this->db->query("DELETE FROM {$sessions} WHERE user_id IS NOT NULL");
        $this->db->query(<<<SQL
            ALTER TABLE {$sessions}
                DROP CONSTRAINT {$sessions}_owner,
                DROP COLUMN user_id, DROP COLUMN profile_id, DROP COLUMN media_file_id,
                DROP COLUMN subtitle_id, DROP COLUMN auth_mark, DROP COLUMN audio_channels
            SQL);
    }
}
