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
        if (SqliteBaseline::up($this->db, 'Identity', true)) {
            return;
        }

        $this->forge->addField([
            'id' => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => false],
            'ip_address inet NOT NULL',
            'timestamp timestamptz DEFAULT CURRENT_TIMESTAMP NOT NULL',
            "data bytea DEFAULT '' NOT NULL",
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('timestamp');
        $this->forge->createTable('ci_sessions');
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Identity', true)) {
            return;
        }

        $this->forge->dropTable('ci_sessions');
    }
}
