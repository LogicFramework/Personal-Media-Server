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
        SqliteBaseline::up($this->db, 'Activity', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Activity', true);
    }
}
