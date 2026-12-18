<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Watch parties: people of this server who watch one file together, each with their own stream,
 * kept at the same place (docs/DATABASE.md). Nothing here is a credential to a file: each member
 * still needs access to it and their own playback session.
 */
class CreateWatchParties extends Migration
{
    public function up(): void
    {
        $this->db->query(
            'CREATE TABLE watch_parties (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code VARCHAR(24) NOT NULL UNIQUE,
                host_user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                media_file_id INTEGER NOT NULL REFERENCES media_files (id) ON DELETE CASCADE,
                playing INTEGER NOT NULL DEFAULT 0,
                position_ms INTEGER NOT NULL DEFAULT 0,
                changed_at_ms INTEGER NOT NULL,
                changed_by INTEGER NULL,
                revision INTEGER NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                expires_at_ms INTEGER NOT NULL
            )',
        );
        $this->db->query(
            'CREATE TABLE watch_party_members (
                party_id INTEGER NOT NULL REFERENCES watch_parties (id) ON DELETE CASCADE,
                user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                name VARCHAR(100) NOT NULL,
                seen_at_ms INTEGER NOT NULL,
                PRIMARY KEY (party_id, user_id)
            )',
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE watch_party_members');
        $this->db->query('DROP TABLE watch_parties');
    }
}
