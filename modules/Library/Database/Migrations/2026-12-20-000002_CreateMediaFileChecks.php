<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What the last decoding check of each file found (docs/DATABASE.md). A file is checked again when
 * its size or modification time changes; the row goes with the file.
 */
class CreateMediaFileChecks extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE media_file_checks (
                media_file_id INTEGER PRIMARY KEY REFERENCES media_files (id) ON DELETE CASCADE,
                size_bytes INTEGER NOT NULL,
                modified_at DATETIME NULL,
                status VARCHAR(10) NOT NULL CHECK (status IN ('ok', 'problem')),
                problems VARCHAR(200) NOT NULL DEFAULT '',
                detail TEXT NULL,
                checked_at DATETIME NOT NULL
            )",
        );
        $this->db->query('CREATE INDEX media_file_checks_status ON media_file_checks (status)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE media_file_checks');
    }
}
