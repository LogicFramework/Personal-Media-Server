<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Players a phone of the same account can control (docs/DATABASE.md): each open player page says
 * what it plays and where it is, and takes the commands waiting for it. Nothing here is a
 * credential to a file. Times are milliseconds since 1970.
 */
final class CreateRemotePlayers extends Migration
{
    public function up(): void
    {
        $this->db->query(
            'CREATE TABLE remote_players (
                id TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                media_file_id INTEGER NOT NULL REFERENCES media_files (id) ON DELETE CASCADE,
                state TEXT NOT NULL CHECK (json_valid(state)),
                seen_at_ms INTEGER NOT NULL,
                created_at TEXT NOT NULL
            )',
        );
        $this->db->query('CREATE INDEX remote_players_user ON remote_players (user_id, seen_at_ms)');
        $this->db->query(
            'CREATE TABLE remote_commands (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                player_id TEXT NOT NULL REFERENCES remote_players (id) ON DELETE CASCADE,
                command TEXT NOT NULL,
                value INTEGER NULL,
                created_at_ms INTEGER NOT NULL
            )',
        );
        $this->db->query('CREATE INDEX remote_commands_player ON remote_commands (player_id, id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE remote_commands');
        $this->db->query('DROP TABLE remote_players');
    }
}
