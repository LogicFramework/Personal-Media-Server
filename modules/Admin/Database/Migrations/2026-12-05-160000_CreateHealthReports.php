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
        if (SqliteBaseline::up($this->db, 'Admin', true)) {
            return;
        }

        $table = $this->db->prefixTable('health_reports');

        $this->db->query(<<<SQL
            CREATE TABLE {$table} (
                id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
                results jsonb NOT NULL,
                checked_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Admin', true)) {
            return;
        }

        $this->forge->dropTable('health_reports');
    }
}
