<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * AI providers (keys encrypted) and the record of every request: provider, purpose,
 * tokens, estimated cost and outcome. Prompts, pages and answers are not stored
 * (docs/DATABASE.md, External sources).
 */
class CreateAiTables extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Sources', false)) {
            return;
        }

        $providers = $this->db->prefixTable('ai_providers');
        $requests  = $this->db->prefixTable('ai_requests');
        $sources   = $this->db->prefixTable('external_sources');
        $sets      = $this->db->prefixTable('extraction_rule_sets');

        $this->db->query(<<<SQL
            CREATE TABLE {$providers} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                kind text NOT NULL CHECK (kind IN ('openai', 'anthropic', 'gemini', 'deepseek', 'ollama', 'openai_compatible')),
                label text NOT NULL,
                base_url text,
                model text NOT NULL,
                api_key_encrypted text,
                enabled boolean NOT NULL DEFAULT false,
                input_price numeric(12, 4) NOT NULL DEFAULT 0 CHECK (input_price >= 0),
                output_price numeric(12, 4) NOT NULL DEFAULT 0 CHECK (output_price >= 0),
                currency text NOT NULL DEFAULT 'USD',
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);

        $this->db->query(<<<SQL
            CREATE TABLE {$requests} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                provider_id bigint REFERENCES {$providers} (id) ON DELETE SET NULL,
                source_id bigint REFERENCES {$sources} (id) ON DELETE SET NULL,
                purpose text NOT NULL,
                status text NOT NULL CHECK (status IN ('ok', 'failed')),
                input_tokens integer NOT NULL DEFAULT 0,
                output_tokens integer NOT NULL DEFAULT 0,
                estimated_cost numeric(14, 6) NOT NULL DEFAULT 0,
                error text,
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        $this->db->query("CREATE INDEX {$requests}_created ON {$requests} (created_at)");
        $this->db->query("CREATE INDEX {$requests}_source ON {$requests} (source_id, created_at)");
        $this->db->query("ALTER TABLE {$sets} ADD CONSTRAINT {$sets}_ai_request FOREIGN KEY (ai_request_id) REFERENCES {$requests} (id) ON DELETE SET NULL");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Sources', false)) {
            return;
        }

        $sets = $this->db->prefixTable('extraction_rule_sets');
        $this->db->query("ALTER TABLE {$sets} DROP CONSTRAINT IF EXISTS {$sets}_ai_request");

        foreach (['ai_requests', 'ai_providers'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($table));
        }
    }
}
