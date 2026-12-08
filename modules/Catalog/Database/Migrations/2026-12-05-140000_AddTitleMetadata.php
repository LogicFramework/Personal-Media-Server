<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * The columns that metadata fills (docs/DATABASE.md). `recognized_name` keeps
 * the name from the file, which discarding provider content has to restore.
 */
class AddTitleMetadata extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Catalog', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Catalog', false);
    }
}
