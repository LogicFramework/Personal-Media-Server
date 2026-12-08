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
        SqliteBaseline::up($this->db, 'Playback', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Playback', false);
    }
}
