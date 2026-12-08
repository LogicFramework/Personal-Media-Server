<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Sources, what they published and what the fetcher remembers about their hosts
 * (docs/DATABASE.md, External sources). The tables stay empty and unused while
 * the module is switched off.
 */
class CreateSources extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Sources', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Sources', true);
    }
}
