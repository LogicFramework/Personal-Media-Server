<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Proof of concept subset of playback_sessions (docs/DATABASE.md). The file is
 * identified by root and path until the media_files table exists.
 */
class CreatePlaybackSessions extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Playback', true)) {
            return;
        }

        $this->db->query(<<<'SQL'
            CREATE TABLE playback_sessions (
                id             uuid PRIMARY KEY,
                token_hash     text NOT NULL UNIQUE,
                media_root_key text NOT NULL,
                relative_path  text NOT NULL,
                target         text NOT NULL CHECK (target IN ('browser', 'cast')),
                mode           text NOT NULL CHECK (mode IN ('direct', 'remux', 'audio_transcode', 'video_transcode')),
                created_at     timestamptz NOT NULL,
                last_seen_at   timestamptz NOT NULL,
                expires_at     timestamptz NOT NULL,
                revoked_at     timestamptz
            )
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Playback', true)) {
            return;
        }

        $this->db->query('DROP TABLE playback_sessions');
    }
}
