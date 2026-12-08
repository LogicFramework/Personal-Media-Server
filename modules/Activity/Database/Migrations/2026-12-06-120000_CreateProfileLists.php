<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Favorites and watchlist of profiles (ACT-02; docs/DATABASE.md, Activity).
 * Like all activity, rows go only with their profile or title.
 */
class CreateProfileLists extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Activity', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Activity', false);
    }
}
