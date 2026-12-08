<?php

declare(strict_types=1);

namespace Modules\Admin\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * The last health check recorded by the worker, for the admin Health page
 * (docs/DATABASE.md). Only one row is kept.
 */
final class CreateHealthReports extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Admin', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Admin', true);
    }
}
