<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What a profile thinks of movies, shows and people, and the titles it wants on the server
 * (docs/DATABASE.md, Activity). Keyed by TMDB's ids, not by rows of `titles` or `people`, so
 * that a mark outlives the expiry of TMDB's data and the deletion of a library, and so that a
 * title the server does not have can be marked too.
 */
final class CreateTasteMarks extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE title_marks (
                profile_id INTEGER NOT NULL REFERENCES profiles (id) ON DELETE CASCADE,
                kind TEXT NOT NULL CHECK (kind IN ('movie', 'show')),
                tmdb_id INTEGER NOT NULL CHECK (tmdb_id > 0),
                mark TEXT NOT NULL CHECK (mark IN ('like', 'dislike', 'hidden')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (profile_id, kind, tmdb_id)
            )",
        );
        $this->db->query(
            "CREATE TABLE person_marks (
                profile_id INTEGER NOT NULL REFERENCES profiles (id) ON DELETE CASCADE,
                tmdb_id INTEGER NOT NULL CHECK (tmdb_id > 0),
                mark TEXT NOT NULL CHECK (mark IN ('like', 'dislike')),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (profile_id, tmdb_id)
            )",
        );
        $this->db->query(
            "CREATE TABLE wanted_titles (
                profile_id INTEGER NOT NULL REFERENCES profiles (id) ON DELETE CASCADE,
                kind TEXT NOT NULL CHECK (kind IN ('movie', 'show')),
                tmdb_id INTEGER NOT NULL CHECK (tmdb_id > 0),
                created_at TEXT NOT NULL,
                PRIMARY KEY (profile_id, kind, tmdb_id)
            )",
        );
        $this->db->query('CREATE INDEX wanted_titles_record ON wanted_titles (kind, tmdb_id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE wanted_titles');
        $this->db->query('DROP TABLE person_marks');
        $this->db->query('DROP TABLE title_marks');
    }
}
