<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Codes with which a television asks to be connected. A row lives until it
 * expires or its token is collected; both codes are kept as SHA-256 hashes.
 */
class CreateDevicePairings extends Migration
{
    public function up(): void
    {
        $this->db->query(<<<'SQL'
            CREATE TABLE device_pairings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_code_hash TEXT NOT NULL,
                user_code_hash TEXT NOT NULL,
                name TEXT NOT NULL,
                platform TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                user_id INTEGER,
                decided_at INTEGER,
                expires_at INTEGER NOT NULL,
                CONSTRAINT device_pairings_name_check CHECK (length(name) BETWEEN 1 AND 60),
                CONSTRAINT device_pairings_platform_check CHECK (platform IN ('android', 'ios', 'google_tv', 'webos', 'tizen')),
                CONSTRAINT device_pairings_status_check CHECK (status IN ('pending', 'approved', 'denied')),
                CONSTRAINT device_pairings_decision_check CHECK (status = 'pending' OR (user_id IS NOT NULL AND decided_at IS NOT NULL)),
                CONSTRAINT device_pairings_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )
            SQL);
        $this->db->query('CREATE UNIQUE INDEX device_pairings_device_code ON device_pairings (device_code_hash)');
        $this->db->query('CREATE UNIQUE INDEX device_pairings_user_code ON device_pairings (user_code_hash)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE IF EXISTS device_pairings');
    }
}
