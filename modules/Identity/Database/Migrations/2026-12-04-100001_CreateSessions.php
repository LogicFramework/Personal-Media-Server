<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Table for CodeIgniter's database session handler.
 */
class CreateSessions extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Identity', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Identity', true);
    }
}
