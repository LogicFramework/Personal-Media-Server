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
        SqliteBaseline::up($this->db, 'Playback', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Playback', true);
    }
}
