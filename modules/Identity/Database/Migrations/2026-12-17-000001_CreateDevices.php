<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The apps and televisions holding an access token. The token itself is Shield's
 * (auth_identities); a row here goes with it. `state` keeps what a browser keeps
 * in its session.
 */
class CreateDevices extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE devices (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                identity_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                platform TEXT NOT NULL,
                scope TEXT NOT NULL,
                state TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(state)),
                created_at INTEGER NOT NULL,
                CONSTRAINT devices_name_check CHECK (length(name) BETWEEN 1 AND 60),
                CONSTRAINT devices_platform_check CHECK (platform IN ('android', 'ios', 'google_tv', 'webos', 'tizen')),
                CONSTRAINT devices_scope_check CHECK (scope IN ('view', 'full')),
                CONSTRAINT devices_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT devices_identity_id_fkey FOREIGN KEY (identity_id) REFERENCES auth_identities(id) ON DELETE CASCADE
            )
            SQL);
        $this->db->query('CREATE UNIQUE INDEX devices_identity ON devices (identity_id)');
        $this->db->query('CREATE INDEX devices_user ON devices (user_id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE IF EXISTS devices');
    }
}
