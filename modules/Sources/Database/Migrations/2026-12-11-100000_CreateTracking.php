<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Followed TV shows and the episodes expected of them (EXT-11, EXT-12; docs/DATABASE.md,
 * External sources). Status and watch state are derived when read, never stored.
 */
class CreateTracking extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Sources', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Sources', false);
    }
}
