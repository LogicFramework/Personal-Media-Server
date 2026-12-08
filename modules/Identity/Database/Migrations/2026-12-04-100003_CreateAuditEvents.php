<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

class CreateAuditEvents extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Identity', false)) {
            return;
        }

        $events   = $this->db->prefixTable('audit_events');
        $profiles = $this->db->prefixTable('profiles');
        $users    = $this->db->prefixTable(config('Auth')->tables['users']);

        $this->db->query(<<<SQL
            CREATE TABLE {$events} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                user_id integer REFERENCES {$users} (id) ON DELETE SET NULL,
                profile_id bigint REFERENCES {$profiles} (id) ON DELETE SET NULL,
                event text NOT NULL,
                ip inet,
                context jsonb NOT NULL DEFAULT '{}',
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);

        $this->db->query("CREATE INDEX {$events}_created_at ON {$events} (created_at)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Identity', false)) {
            return;
        }

        $this->forge->dropTable('audit_events');
    }
}
