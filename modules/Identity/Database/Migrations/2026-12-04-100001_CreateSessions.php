<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Table for CodeIgniter's database session handler.
 */
class CreateSessions extends Migration
{
    public function up(): void
    {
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
        $this->forge->dropTable('ci_sessions');
    }
}
