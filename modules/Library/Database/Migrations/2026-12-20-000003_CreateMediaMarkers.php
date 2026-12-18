<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Audio fingerprints of the start and end of episodes, and the intro and credits found by comparing
 * the episodes of a season (docs/DATABASE.md). Both go with the file.
 */
class CreateMediaMarkers extends Migration
{
    public function up(): void
    {
        $this->db->query(
            'CREATE TABLE audio_fingerprints (
                media_file_id INTEGER PRIMARY KEY REFERENCES media_files (id) ON DELETE CASCADE,
                size_bytes INTEGER NOT NULL,
                modified_at DATETIME NULL,
                head TEXT NOT NULL,
                tail TEXT NOT NULL,
                tail_offset_ms INTEGER NOT NULL,
                created_at DATETIME NOT NULL,
                analyzed_at DATETIME NULL
            )',
        );
        $this->db->query(
            "CREATE TABLE media_markers (
                media_file_id INTEGER NOT NULL REFERENCES media_files (id) ON DELETE CASCADE,
                kind VARCHAR(10) NOT NULL CHECK (kind IN ('intro', 'credits')),
                start_ms INTEGER NOT NULL,
                end_ms INTEGER NOT NULL,
                PRIMARY KEY (media_file_id, kind)
            )",
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE media_markers');
        $this->db->query('DROP TABLE audio_fingerprints');
    }
}
