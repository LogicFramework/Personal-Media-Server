<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Versioned extraction rules and the page samples they are validated on
 * (docs/DATABASE.md, External sources).
 */
class CreateExtractionRules extends Migration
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
