<?php

declare(strict_types=1);

namespace Modules\Jobs\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * The job queue (ADR-02, docs/DATABASE.md).
 */
final class CreateJobs extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Jobs', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Jobs', true);
    }
}
