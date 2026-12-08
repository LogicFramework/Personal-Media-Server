<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * What TMDB said besides the title itself (docs/DATABASE.md). Everything here
 * records when it was fetched, because it expires (MET-04).
 */
class CreateMetadataTables extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Metadata', true)) {
            return;
        }

        $table  = fn (string $name): string => $this->db->prefixTable($name);
        $titles = $table('titles');

        $this->db->query(<<<SQL
            CREATE TABLE {$table('title_matches')} (
                title_id bigint PRIMARY KEY REFERENCES {$titles} (id) ON DELETE CASCADE,
                status text NOT NULL CHECK (status IN ('matched', 'needs_review', 'no_candidates')),
                reason text,
                confidence real CHECK (confidence BETWEEN 0 AND 1),
                candidates jsonb NOT NULL DEFAULT '[]'::jsonb,
                fetched_at timestamptz NOT NULL
            )
            SQL);
        $this->db->query(<<<SQL
            CREATE TABLE {$table('genres')} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                tmdb_id integer NOT NULL UNIQUE,
                name text NOT NULL,
                fetched_at timestamptz NOT NULL
            )
            SQL);
        $this->db->query(<<<SQL
            CREATE TABLE {$table('title_genres')} (
                title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                genre_id bigint NOT NULL REFERENCES {$table('genres')} (id) ON DELETE CASCADE,
                PRIMARY KEY (title_id, genre_id)
            )
            SQL);
        $this->db->query("CREATE INDEX {$table('title_genres')}_genre ON {$table('title_genres')} (genre_id)");
        $this->db->query(<<<SQL
            CREATE TABLE {$table('people')} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                tmdb_id integer NOT NULL UNIQUE,
                name text NOT NULL,
                fetched_at timestamptz NOT NULL
            )
            SQL);
        $this->db->query(<<<SQL
            CREATE TABLE {$table('credits')} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                person_id bigint NOT NULL REFERENCES {$table('people')} (id) ON DELETE CASCADE,
                role text NOT NULL CHECK (role IN ('actor', 'director', 'writer')),
                character_name text,
                position integer NOT NULL
            )
            SQL);
        $this->db->query("CREATE INDEX {$table('credits')}_title ON {$table('credits')} (title_id)");
        $this->db->query("CREATE INDEX {$table('credits')}_person ON {$table('credits')} (person_id)");
        $this->db->query(<<<SQL
            CREATE TABLE {$table('images')} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                title_id bigint NOT NULL REFERENCES {$titles} (id) ON DELETE CASCADE,
                kind text NOT NULL CHECK (kind IN ('poster', 'backdrop', 'still', 'portrait')),
                source text NOT NULL DEFAULT 'tmdb' CHECK (source IN ('tmdb', 'manual')),
                remote_path text,
                local_name text UNIQUE,
                width integer,
                height integer,
                attempted_at timestamptz,
                fetched_at timestamptz,
                UNIQUE (title_id, kind)
            )
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Metadata', true)) {
            return;
        }

        foreach (['images', 'credits', 'people', 'title_genres', 'genres', 'title_matches'] as $table) {
            $this->forge->dropTable($table);
        }
    }
}
