<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

class CreateProfiles extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Identity', false)) {
            return;
        }

        $profiles = $this->db->prefixTable('profiles');
        $users    = $this->db->prefixTable(config('Auth')->tables['users']);

        $this->db->query(<<<SQL
            CREATE TABLE {$profiles} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                user_id integer NOT NULL REFERENCES {$users} (id) ON DELETE CASCADE,
                name text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 30),
                avatar text NOT NULL,
                pin_hash text,
                pin_failed_attempts smallint NOT NULL DEFAULT 0,
                pin_lockouts smallint NOT NULL DEFAULT 0,
                pin_locked_until timestamptz,
                locale text NOT NULL DEFAULT 'en',
                preferred_audio_lang text,
                preferred_subtitle_lang text,
                subtitle_mode text NOT NULL DEFAULT 'off' CHECK (subtitle_mode IN ('off', 'forced', 'always')),
                view_mode text NOT NULL DEFAULT 'grid' CHECK (view_mode IN ('grid', 'list')),
                autoplay_next boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);

        $this->db->query("CREATE UNIQUE INDEX {$profiles}_user_name ON {$profiles} (user_id, lower(name))");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Identity', false)) {
            return;
        }

        $this->forge->dropTable('profiles');
    }
}
