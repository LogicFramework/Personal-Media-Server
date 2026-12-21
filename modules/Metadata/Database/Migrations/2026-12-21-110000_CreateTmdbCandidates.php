<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Records of movies and shows the server does not have, as TMDB sends them beside what the
 * server asks for anyway (a title's recommendations, a person's credits), and the recommendation
 * lists of those few that are looked up on their own (docs/DATABASE.md, Catalog and metadata).
 * Shared by every account: nothing here says who looked at what.
 */
final class CreateTmdbCandidates extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE tmdb_candidates (
                kind TEXT NOT NULL CHECK (kind IN ('movie', 'show')),
                tmdb_id INTEGER NOT NULL CHECK (tmdb_id > 0),
                name TEXT NOT NULL,
                release_date TEXT NULL,
                poster_path TEXT NULL,
                overview TEXT NULL,
                genre_ids TEXT NOT NULL DEFAULT '[]',
                rating REAL NULL,
                votes INTEGER NULL,
                original_language TEXT NULL,
                imdb_id TEXT NULL,
                fetched_at TEXT NOT NULL,
                full_fetched_at TEXT NULL,
                attempted_at TEXT NULL,
                PRIMARY KEY (kind, tmdb_id)
            )",
        );
        $this->db->query('CREATE INDEX tmdb_candidates_fetched ON tmdb_candidates (fetched_at)');
        $this->db->query(
            "CREATE TABLE candidate_recommendations (
                kind TEXT NOT NULL CHECK (kind IN ('movie', 'show')),
                source_tmdb_id INTEGER NOT NULL,
                tmdb_id INTEGER NOT NULL,
                position INTEGER NOT NULL,
                PRIMARY KEY (kind, source_tmdb_id, tmdb_id),
                FOREIGN KEY (kind, source_tmdb_id) REFERENCES tmdb_candidates (kind, tmdb_id) ON DELETE CASCADE
            )",
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE candidate_recommendations');
        $this->db->query('DROP TABLE tmdb_candidates');
    }
}
