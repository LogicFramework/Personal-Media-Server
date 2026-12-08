<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Downloads of authorized sources (EXT-13; docs/DATABASE.md, External sources) and the
 * method that found each item, which decides whether its address may be used without
 * an administrator's approval.
 */
class CreateDownloads extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Sources', false)) {
            return;
        }

        $tasks   = $this->db->prefixTable('download_tasks');
        $sources = $this->db->prefixTable('external_sources');
        $items   = $this->db->prefixTable('external_items');
        $users   = $this->db->prefixTable(config('Auth')->tables['users']);

        $this->db->query("ALTER TABLE {$items} ADD COLUMN found_by text CHECK (found_by IN ('api', 'wordpress', 'feed', 'structured', 'rules'))");

        $this->db->query(<<<SQL
            CREATE TABLE {$tasks} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                source_id bigint NOT NULL REFERENCES {$sources} (id) ON DELETE CASCADE,
                external_item_id bigint NOT NULL UNIQUE REFERENCES {$items} (id) ON DELETE CASCADE,
                url text NOT NULL,
                status text NOT NULL DEFAULT 'queued' CHECK (status IN ('awaiting_approval', 'queued', 'running', 'completed', 'failed', 'refused')),
                requires_approval boolean NOT NULL DEFAULT false,
                approved_by integer REFERENCES {$users} (id) ON DELETE SET NULL,
                approved_at timestamptz,
                expected_sha256 text CHECK (expected_sha256 ~ '^[0-9a-f]{64}$'),
                size_bytes bigint CHECK (size_bytes >= 0),
                sha256 text,
                destination_path text,
                error text,
                created_at timestamptz NOT NULL DEFAULT now(),
                started_at timestamptz,
                finished_at timestamptz
            )
            SQL);
        $this->db->query("CREATE INDEX {$tasks}_status ON {$tasks} (status)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Sources', false)) {
            return;
        }

        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('download_tasks'));
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('external_items') . ' DROP COLUMN IF EXISTS found_by');
    }
}
