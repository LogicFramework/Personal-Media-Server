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
        SqliteBaseline::up($this->db, 'Playback', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Playback', false);
    }
}
