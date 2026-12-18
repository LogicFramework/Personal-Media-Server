<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * More of what TMDB already answers with: the status, network, tagline, languages, IMDb id and
 * trailer of a title, its recommendations, its texts in the other interface languages, the
 * photographs and biographies of people, and title logos. Times are UTC.
 *
 * Titles matched before this are asked once more, so that they get all of it too.
 */
final class AddTmdbExtras extends Migration
{
    private const REQUESTED = '9999-12-31 00:00:00';

    private const OLD_IMAGES = "CREATE TABLE images_rebuilt (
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
        CONSTRAINT images_collection_kind CHECK (((collection_id IS NULL) OR (kind IN ('poster', 'backdrop')))),
        CONSTRAINT images_kind_check CHECK ((kind IN ('poster', 'backdrop', 'still', 'portrait'))),
        CONSTRAINT images_owner CHECK (((title_id IS NULL) <> (collection_id IS NULL))),
        CONSTRAINT images_source_check CHECK ((source IN ('tmdb', 'manual'))),
        CONSTRAINT images_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
        CONSTRAINT images_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE,
        CONSTRAINT images_collection_unique UNIQUE (collection_id, kind),
        CONSTRAINT images_local_name_key UNIQUE (local_name),
        CONSTRAINT images_title_id_kind_key UNIQUE (title_id, kind)
    )";

    /** A picture belongs to a title, a collection or a person; a person has portraits only. */
    private const NEW_IMAGES = "CREATE TABLE images_rebuilt (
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
        CONSTRAINT images_source_check CHECK ((source IN ('tmdb', 'manual'))),
        CONSTRAINT images_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
        CONSTRAINT images_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE,
        CONSTRAINT images_person_id_fkey FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE,
        CONSTRAINT images_collection_unique UNIQUE (collection_id, kind),
        CONSTRAINT images_person_unique UNIQUE (person_id, kind),
        CONSTRAINT images_local_name_key UNIQUE (local_name),
        CONSTRAINT images_title_id_kind_key UNIQUE (title_id, kind)
    )";

    private const COLUMNS = 'id, title_id, kind, source, remote_path, local_name, width, height, attempted_at, fetched_at, collection_id';

    public function up(): void
    {
        $this->db->query(
            'CREATE TABLE title_extras (
                title_id INTEGER PRIMARY KEY REFERENCES titles (id) ON DELETE CASCADE,
                tagline TEXT,
                status TEXT,
                original_language TEXT,
                origin_country TEXT,
                imdb_id TEXT,
                network TEXT,
                next_air_date TEXT,
                trailer_key TEXT,
                fetched_at TEXT NOT NULL
            )',
        );
        $this->db->query('CREATE INDEX title_extras_language ON title_extras (original_language)');
        $this->db->query(
            'CREATE TABLE title_recommendations (
                title_id INTEGER NOT NULL REFERENCES titles (id) ON DELETE CASCADE,
                tmdb_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (title_id, tmdb_id)
            )',
        );
        $this->db->query(
            'CREATE TABLE title_translations (
                title_id INTEGER NOT NULL REFERENCES titles (id) ON DELETE CASCADE,
                locale TEXT NOT NULL,
                name TEXT,
                overview TEXT,
                tagline TEXT,
                PRIMARY KEY (title_id, locale)
            )',
        );
        // The day up to which the change lists of TMDB were read, by kind ("movie", "show").
        $this->db->query('CREATE TABLE tmdb_change_checks (kind TEXT PRIMARY KEY, checked_on TEXT NOT NULL)');

        foreach (['profile_path TEXT', 'biographies TEXT CHECK (biographies IS NULL OR json_valid(biographies))', 'birthday TEXT', 'deathday TEXT', 'place_of_birth TEXT', 'details_fetched_at TEXT', 'details_attempted_at TEXT'] as $column) {
            $this->db->query("ALTER TABLE people ADD COLUMN {$column}");
        }

        // No portrait was ever stored: the kind was allowed for titles, and is for people now.
        $this->db->query("DELETE FROM images WHERE kind = 'portrait'");
        $this->rebuildImages(self::NEW_IMAGES);

        // Asked once more: what they hold stays shown until the new answer is there.
        $this->db->query(
            "UPDATE titles SET metadata_attempted_at = ? WHERE kind IN ('movie', 'show') AND metadata_status = 'matched' AND tmdb_id IS NOT NULL",
            [self::REQUESTED],
        );
        $this->db->query(
            "UPDATE titles SET metadata_attempted_at = ? WHERE kind = 'season'
             AND parent_id IN (SELECT id FROM titles WHERE kind = 'show' AND metadata_status = 'matched' AND tmdb_id IS NOT NULL)",
            [self::REQUESTED],
        );
    }

    public function down(): void
    {
        $this->db->query("DELETE FROM images WHERE person_id IS NOT NULL OR kind = 'logo'");
        $this->rebuildImages(self::OLD_IMAGES);

        foreach (['profile_path', 'biographies', 'birthday', 'deathday', 'place_of_birth', 'details_fetched_at', 'details_attempted_at'] as $column) {
            $this->db->query("ALTER TABLE people DROP COLUMN {$column}");
        }

        foreach (['tmdb_change_checks', 'title_translations', 'title_recommendations', 'title_extras'] as $table) {
            $this->db->query("DROP TABLE {$table}");
        }
    }

    /**
     * SQLite cannot change a CHECK constraint, so the table is rebuilt, the way its
     * documentation prescribes. The ids stay, and so does the counter that gives the next
     * one: an address of a deleted picture must never show another.
     */
    private function rebuildImages(string $create): void
    {
        $this->db->query('PRAGMA foreign_keys = OFF');

        if ((int) ($this->db->query('PRAGMA foreign_keys')->getRow()->foreign_keys ?? 0) !== 0) {
            throw new RuntimeException('Foreign keys cannot be turned off here; run the migration outside a transaction.');
        }

        $next = (int) ($this->db->query("SELECT seq FROM sqlite_sequence WHERE name = 'images'")->getRow()->seq ?? 0);

        $this->db->query('DROP TABLE IF EXISTS images_rebuilt');
        $this->db->query($create);
        $this->db->query('INSERT INTO images_rebuilt (' . self::COLUMNS . ') SELECT ' . self::COLUMNS . ' FROM images');
        $this->db->query('DROP TABLE images');
        $this->db->query('ALTER TABLE images_rebuilt RENAME TO images');
        $this->db->query("DELETE FROM sqlite_sequence WHERE name = 'images'");
        $this->db->query("INSERT INTO sqlite_sequence (name, seq) VALUES ('images', ?)", [$next]);
        $this->db->query('PRAGMA foreign_keys = ON');
    }
}
