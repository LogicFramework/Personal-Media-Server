<?php

declare(strict_types=1);

namespace Modules\Playback\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The pictures shown above the seek bar: per file, which sheets of small frames were made below
 * the cache directory, and how to read them (docs/DATABASE.md). A file is done again when its size
 * or modification time changes; the row goes with the file.
 */
final class CreateMediaThumbnails extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE media_thumbnails (
                media_file_id INTEGER PRIMARY KEY REFERENCES media_files (id) ON DELETE CASCADE,
                size_bytes INTEGER NOT NULL,
                modified_at TEXT NULL,
                status TEXT NOT NULL CHECK (status IN ('ready', 'failed')),
                directory TEXT NULL,
                interval_ms INTEGER NULL,
                tile_width INTEGER NULL,
                tile_height INTEGER NULL,
                columns INTEGER NULL,
                rows INTEGER NULL,
                sheets INTEGER NULL,
                count INTEGER NULL,
                detail TEXT NULL,
                made_at TEXT NOT NULL
            )",
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE media_thumbnails');
    }
}
