<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * A picture may also be a frame of the title's own file (source "frame"): for an episode TMDB
 * has no picture of. Its remote_path says which file it was taken from.
 */
final class AllowFrameImages extends Migration
{
    private const COLUMNS = 'id, title_id, kind, source, remote_path, local_name, width, height, attempted_at, fetched_at, collection_id, person_id';

    public function up(): void
    {
        $this->rebuild("'tmdb', 'manual', 'frame'");
    }

    public function down(): void
    {
        $this->db->query("DELETE FROM images WHERE source = 'frame'");
        $this->rebuild("'tmdb', 'manual'");
    }

    /**
     * SQLite cannot change a CHECK constraint, so the table is rebuilt. The ids stay, and so does
     * the counter that gives the next one: an address of a deleted picture must never show another.
     */
    private function rebuild(string $sources): void
    {
        $this->db->query('PRAGMA foreign_keys = OFF');

        if ((int) ($this->db->query('PRAGMA foreign_keys')->getRow()->foreign_keys ?? 0) !== 0) {
            throw new RuntimeException('Foreign keys cannot be turned off here; run the migration outside a transaction.');
        }

        $next = (int) ($this->db->query("SELECT seq FROM sqlite_sequence WHERE name = 'images'")->getRow()->seq ?? 0);

        $this->db->query('DROP TABLE IF EXISTS images_rebuilt');
        $this->db->query("CREATE TABLE images_rebuilt (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title_id INTEGER,
            kind TEXT NOT NULL,
            source TEXT NOT NULL DEFAULT 'tmdb',
            remote_path TEXT,
            local_name TEXT,
            width INTEGER,
            height INTEGER,
            attempted_at TEXT,
            fetched_at TEXT,
            collection_id INTEGER,
            person_id INTEGER,
            CONSTRAINT images_collection_kind CHECK (((collection_id IS NULL) OR (kind IN ('poster', 'backdrop')))),
            CONSTRAINT images_person_kind CHECK (((person_id IS NULL) = (kind <> 'portrait'))),
            CONSTRAINT images_kind_check CHECK ((kind IN ('poster', 'backdrop', 'still', 'portrait', 'logo'))),
            CONSTRAINT images_owner CHECK (((title_id IS NOT NULL) + (collection_id IS NOT NULL) + (person_id IS NOT NULL) = 1)),
            CONSTRAINT images_source_check CHECK ((source IN ({$sources}))),
            CONSTRAINT images_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
            CONSTRAINT images_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE,
            CONSTRAINT images_person_id_fkey FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE,
            CONSTRAINT images_collection_unique UNIQUE (collection_id, kind),
            CONSTRAINT images_person_unique UNIQUE (person_id, kind),
            CONSTRAINT images_local_name_key UNIQUE (local_name),
            CONSTRAINT images_title_id_kind_key UNIQUE (title_id, kind)
        )");
        $this->db->query('INSERT INTO images_rebuilt (' . self::COLUMNS . ') SELECT ' . self::COLUMNS . ' FROM images');
        $this->db->query('DROP TABLE images');
        $this->db->query('ALTER TABLE images_rebuilt RENAME TO images');
        $this->db->query("DELETE FROM sqlite_sequence WHERE name = 'images'");
        $this->db->query("INSERT INTO sqlite_sequence (name, seq) VALUES ('images', ?)", [$next]);
        $this->db->query('PRAGMA foreign_keys = ON');
    }
}
