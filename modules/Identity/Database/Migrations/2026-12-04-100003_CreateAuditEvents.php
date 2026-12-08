<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

class CreateAuditEvents extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Identity', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Identity', false);
    }
}
