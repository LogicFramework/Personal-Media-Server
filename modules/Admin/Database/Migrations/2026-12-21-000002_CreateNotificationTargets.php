<?php

declare(strict_types=1);

namespace Modules\Admin\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Where an administrator has news sent (ADM-09, docs/DATABASE.md, Admin): an ntfy topic or a
 * webhook. Addresses, topics, tokens and signing secrets are kept sealed in `config` (encrypted with
 * the installation key); only the host is stored readable, to name the target on the page.
 */
final class CreateNotificationTargets extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE notification_targets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL CHECK (kind IN ('ntfy', 'webhook')),
                host TEXT NOT NULL CHECK (length(host) BETWEEN 1 AND 300),
                config TEXT NOT NULL CHECK (length(config) > 0),
                events TEXT NOT NULL CHECK (json_valid(events)),
                last_status TEXT NULL CHECK (last_status IS NULL OR last_status IN ('sent', 'failed')),
                last_error TEXT NULL CHECK (last_error IS NULL OR length(last_error) <= 100),
                last_at TEXT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE notification_targets');
    }
}
