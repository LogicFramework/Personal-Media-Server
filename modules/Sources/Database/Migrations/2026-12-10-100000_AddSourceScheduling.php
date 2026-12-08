<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * What scheduling and self-healing need to remember (EXTERNAL-SOURCES §7): how the
 * last runs went, how often regeneration was tried and when it may be tried again,
 * and the record of every scan.
 */
class AddSourceScheduling extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Sources', false)) {
            return;
        }

        $sources   = $this->db->prefixTable('external_sources');
        $runs      = $this->db->prefixTable('source_scan_runs');
        $sets      = $this->db->prefixTable('extraction_rule_sets');
        $providers = $this->db->prefixTable('ai_providers');

        $this->db->query(<<<SQL
            ALTER TABLE {$sources}
                ADD COLUMN consecutive_bad_runs integer NOT NULL DEFAULT 0 CHECK (consecutive_bad_runs >= 0),
                ADD COLUMN regeneration_attempts integer NOT NULL DEFAULT 0 CHECK (regeneration_attempts >= 0),
                ADD COLUMN regeneration_cooldown_until timestamptz,
                ADD COLUMN auto_activate boolean NOT NULL DEFAULT false,
                ADD COLUMN last_item_count integer NOT NULL DEFAULT 0 CHECK (last_item_count >= 0),
                ADD COLUMN last_scan_at timestamptz,
                ADD COLUMN ai_provider_id bigint REFERENCES {$providers} (id) ON DELETE SET NULL
            SQL);

        $this->db->query(<<<SQL
            CREATE TABLE {$runs} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                source_id bigint NOT NULL REFERENCES {$sources} (id) ON DELETE CASCADE,
                rule_set_id bigint REFERENCES {$sets} (id) ON DELETE SET NULL,
                status text NOT NULL DEFAULT 'running' CHECK (status IN ('running', 'ok', 'bad', 'error', 'blocked')),
                method text,
                items_found integer NOT NULL DEFAULT 0,
                items_added integer NOT NULL DEFAULT 0,
                message text,
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz
            )
            SQL);
        $this->db->query("CREATE INDEX {$runs}_source ON {$runs} (source_id, started_at DESC)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Sources', false)) {
            return;
        }

        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('source_scan_runs'));
        $this->db->query(
            'ALTER TABLE ' . $this->db->prefixTable('external_sources')
            . ' DROP COLUMN consecutive_bad_runs, DROP COLUMN regeneration_attempts, DROP COLUMN regeneration_cooldown_until,'
            . ' DROP COLUMN auto_activate, DROP COLUMN last_item_count, DROP COLUMN last_scan_at, DROP COLUMN ai_provider_id',
        );
    }
}
