<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Remembers which browser started a session, and indexes the sessions the
 * stream supervisor reads twice a second: HLS ones that are not over.
 */
class AddWebSessionToPlaybackSessions extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE playback_sessions ADD COLUMN web_session_hash TEXT');
        $this->db->query("CREATE INDEX playback_sessions_streams ON playback_sessions (created_at) WHERE mode != 'direct' AND status != 'stopped'");
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX playback_sessions_streams');
        $this->db->query('ALTER TABLE playback_sessions DROP COLUMN web_session_hash');
    }
}
