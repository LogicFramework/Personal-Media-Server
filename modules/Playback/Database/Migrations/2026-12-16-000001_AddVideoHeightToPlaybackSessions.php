<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The tallest picture a video transcode may produce for its client, decided
 * when the session is created and read by the stream supervisor.
 */
class AddVideoHeightToPlaybackSessions extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE playback_sessions ADD COLUMN video_height INTEGER');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE playback_sessions DROP COLUMN video_height');
    }
}
