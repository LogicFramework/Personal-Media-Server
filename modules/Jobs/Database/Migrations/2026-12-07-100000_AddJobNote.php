<?php

declare(strict_types=1);

namespace Modules\Jobs\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * A short note on what a running job is doing ("reading|340|1017"), written with
 * its heartbeat and shown to administrators.
 */
final class AddJobNote extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Jobs', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Jobs', false);
    }
}
