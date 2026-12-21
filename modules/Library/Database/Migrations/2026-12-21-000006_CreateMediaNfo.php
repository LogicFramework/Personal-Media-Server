<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * NFO files found next to videos and what was read from them, and which of them each
 * video uses (REC-08, docs/DATABASE.md). Read only; the files themselves are never written.
 */
class CreateMediaNfo extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE media_nfo (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_folder_id INTEGER NOT NULL REFERENCES library_folders (id) ON DELETE CASCADE,
                relative_path TEXT NOT NULL,
                size_bytes INTEGER NOT NULL,
                modified_epoch INTEGER NOT NULL,
                kind TEXT NULL CHECK (kind IS NULL OR kind IN ('movie', 'tvshow', 'episode', 'link')),
                problem TEXT NULL,
                tmdb_id INTEGER NULL,
                imdb_id TEXT NULL,
                tvdb_id INTEGER NULL,
                title TEXT NULL,
                original_title TEXT NULL,
                year INTEGER NULL,
                plot TEXT NULL,
                episodes TEXT NULL CHECK (episodes IS NULL OR json_valid(episodes)),
                read_at DATETIME NOT NULL,
                CHECK ((kind IS NULL) = (problem IS NOT NULL)),
                UNIQUE (library_folder_id, relative_path)
            )",
        );
        $this->db->query(
            'CREATE TABLE media_file_nfo (
                media_file_id INTEGER PRIMARY KEY REFERENCES media_files (id) ON DELETE CASCADE,
                nfo_id INTEGER NULL REFERENCES media_nfo (id) ON DELETE SET NULL,
                show_nfo_id INTEGER NULL REFERENCES media_nfo (id) ON DELETE SET NULL
            )',
        );
        $this->db->query('CREATE INDEX media_file_nfo_nfo ON media_file_nfo (nfo_id)');
        $this->db->query('CREATE INDEX media_file_nfo_show ON media_file_nfo (show_nfo_id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE media_file_nfo');
        $this->db->query('DROP TABLE media_nfo');
    }
}
