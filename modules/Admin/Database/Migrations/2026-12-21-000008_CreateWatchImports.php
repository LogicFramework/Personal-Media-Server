<?php

declare(strict_types=1);

namespace Modules\Admin\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Imports of watch history from Jellyfin, Emby or Plex (ADM-10, docs/DATABASE.md, Admin). The
 * server's address and key are kept sealed in `secret` (encrypted with the installation key) only
 * while the run needs them: set to null when it ends, fails, is cancelled or `expires_at` passes.
 * Only the host is stored readable. Users, mapping, preview and result are JSON with counts and
 * titles, never what a person watched beyond that list.
 */
final class CreateWatchImports extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE watch_imports (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                source TEXT NOT NULL CHECK (source IN ('jellyfin', 'emby', 'plex')),
                host TEXT NOT NULL CHECK (length(host) BETWEEN 1 AND 300),
                secret TEXT NULL,
                status TEXT NOT NULL CHECK (status IN ('connecting', 'connected', 'previewing', 'previewed', 'importing', 'done', 'failed', 'cancelled')),
                users TEXT NULL CHECK (users IS NULL OR json_valid(users)),
                mapping TEXT NULL CHECK (mapping IS NULL OR json_valid(mapping)),
                preview TEXT NULL CHECK (preview IS NULL OR json_valid(preview)),
                result TEXT NULL CHECK (result IS NULL OR json_valid(result)),
                error TEXT NULL CHECK (error IS NULL OR length(error) <= 100),
                created_by INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at TEXT NOT NULL
            )",
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE watch_imports');
    }
}
