<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Versioned extraction rules and the page samples they are validated on
 * (docs/DATABASE.md, External sources).
 */
class CreateExtractionRules extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Sources', false)) {
            return;
        }

        $sources = $this->db->prefixTable('external_sources');
        $sets    = $this->db->prefixTable('extraction_rule_sets');
        $samples = $this->db->prefixTable('page_samples');
        $users   = $this->db->prefixTable(config('Auth')->tables['users']);

        $this->db->query(<<<SQL
            CREATE TABLE {$sets} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                source_id bigint NOT NULL REFERENCES {$sources} (id) ON DELETE CASCADE,
                page_type text NOT NULL,
                version integer NOT NULL,
                schema_version integer NOT NULL,
                rules jsonb NOT NULL,
                origin text NOT NULL CHECK (origin IN ('ai', 'manual')),
                status text NOT NULL CHECK (status IN ('candidate', 'active', 'degraded', 'retired', 'rejected')),
                validation_report jsonb NOT NULL DEFAULT '{}',
                structure_fingerprint text,
                ai_request_id bigint,
                approved_by integer REFERENCES {$users} (id) ON DELETE SET NULL,
                activated_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (source_id, page_type, version)
            )
            SQL);
        $this->db->query("CREATE UNIQUE INDEX {$sets}_active ON {$sets} (source_id, page_type) WHERE status IN ('active', 'degraded')");

        $this->db->query(<<<SQL
            CREATE TABLE {$samples} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                source_id bigint NOT NULL REFERENCES {$sources} (id) ON DELETE CASCADE,
                page_type text NOT NULL,
                url text NOT NULL,
                content_reduced text NOT NULL,
                fetched_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (source_id, page_type, url)
            )
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Sources', false)) {
            return;
        }

        foreach (['page_samples', 'extraction_rule_sets'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($table));
        }
    }
}
