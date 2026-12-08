<?php

declare(strict_types=1);

namespace Modules\Jobs\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * The job queue (ADR-02, docs/DATABASE.md). Written as SQL because it needs
 * jsonb, timestamptz defaults and partial indexes.
 */
final class CreateJobs extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Jobs', true)) {
            return;
        }

        $table  = $this->db->prefixTable('jobs');
        $prefix = $this->db->DBPrefix;

        $this->db->query(<<<SQL
            CREATE TABLE {$table} (
                id                  bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                queue               text        NOT NULL DEFAULT 'default',
                type                text        NOT NULL,
                payload             jsonb       NOT NULL DEFAULT '{}'::jsonb,
                status              text        NOT NULL DEFAULT 'queued'
                                    CHECK (status IN ('queued', 'running', 'done', 'failed', 'cancelled')),
                priority            smallint    NOT NULL DEFAULT 0,
                attempts            integer     NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                max_attempts        integer     NOT NULL DEFAULT 3 CHECK (max_attempts > 0),
                available_at        timestamptz NOT NULL DEFAULT now(),
                reservation         text        NULL,
                reserved_at         timestamptz NULL,
                heartbeat_at        timestamptz NULL,
                cancel_requested_at timestamptz NULL,
                progress            smallint    NOT NULL DEFAULT 0 CHECK (progress BETWEEN 0 AND 100),
                dedupe_key          text        NULL,
                error               text        NULL,
                created_at          timestamptz NOT NULL DEFAULT now(),
                updated_at          timestamptz NOT NULL DEFAULT now()
            )
            SQL);

        $this->db->query("CREATE UNIQUE INDEX {$prefix}jobs_dedupe_active ON {$table} (dedupe_key) "
            . "WHERE dedupe_key IS NOT NULL AND status IN ('queued', 'running')");
        $this->db->query("CREATE INDEX {$prefix}jobs_reserve ON {$table} (queue, priority DESC, available_at, id) "
            . "WHERE status = 'queued'");
        $this->db->query("CREATE INDEX {$prefix}jobs_status_updated ON {$table} (status, updated_at)");
        $this->db->query("CREATE INDEX {$prefix}jobs_dedupe ON {$table} (dedupe_key, id) WHERE dedupe_key IS NOT NULL");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Jobs', true)) {
            return;
        }

        $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable('jobs'));
    }
}
