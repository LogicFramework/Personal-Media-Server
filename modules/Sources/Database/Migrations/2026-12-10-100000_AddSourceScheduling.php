<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * What scheduling and self-healing need to remember (EXTERNAL-SOURCES §7): how the
 * last runs went, how often regeneration was tried and when it may be tried again,
 * and the record of every scan.
 */
class AddSourceScheduling extends Migration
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
