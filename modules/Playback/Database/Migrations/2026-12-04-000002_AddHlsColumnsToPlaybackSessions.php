<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * State shared between PHP-FPM and the stream supervisor for HLS sessions.
 */
class AddHlsColumnsToPlaybackSessions extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Playback', false)) {
            return;
        }

        $this->db->query(<<<'SQL'
            ALTER TABLE playback_sessions
                ADD COLUMN status             text    NOT NULL DEFAULT 'created'
                    CHECK (status IN ('created', 'active', 'complete', 'idle', 'failed', 'stopped')),
                ADD COLUMN generation         integer NOT NULL DEFAULT 1,
                ADD COLUMN start_offset_ms    bigint  NOT NULL DEFAULT 0,
                ADD COLUMN actual_offset_ms   bigint,
                ADD COLUMN audio_stream_index integer,
                ADD COLUMN process_id         integer,
                ADD COLUMN error              text
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Playback', false)) {
            return;
        }

        $this->db->query(<<<'SQL'
            ALTER TABLE playback_sessions
                DROP COLUMN status, DROP COLUMN generation, DROP COLUMN start_offset_ms,
                DROP COLUMN actual_offset_ms, DROP COLUMN audio_stream_index,
                DROP COLUMN process_id, DROP COLUMN error
            SQL);
    }
}
