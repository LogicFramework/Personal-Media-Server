<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Movie collections (docs/DATABASE.md): the series a metadata source says movies
 * belong to. A movie belongs to at most one. The row is deleted with its last
 * movie, and a movie's link is cleared with what the source said about it.
 * `collection_checked` is false for movies matched before collections existed,
 * which the next metadata run looks up once more to learn theirs.
 */
class CreateCollections extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Catalog', false)) {
            return;
        }

        $titles      = $this->db->prefixTable('titles');
        $collections = $this->db->prefixTable('collections');

        $this->db->query(<<<SQL
            CREATE TABLE {$collections} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                tmdb_id integer NOT NULL UNIQUE,
                name text NOT NULL CHECK (name <> ''),
                sort_name text NOT NULL,
                search_name text NOT NULL,
                overview text,
                fetched_at timestamptz NOT NULL,
                details_fetched_at timestamptz,
                details_attempted_at timestamptz
            )
            SQL);
        $this->db->query(<<<SQL
            ALTER TABLE {$titles}
                ADD COLUMN collection_id bigint REFERENCES {$collections} (id) ON DELETE SET NULL,
                ADD COLUMN collection_checked boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT {$titles}_collection_movie CHECK (collection_id IS NULL OR kind = 'movie')
            SQL);
        $this->db->query("CREATE INDEX {$titles}_collection ON {$titles} (collection_id) WHERE collection_id IS NOT NULL");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Catalog', false)) {
            return;
        }

        $titles = $this->db->prefixTable('titles');

        $this->db->query("ALTER TABLE {$titles} DROP CONSTRAINT {$titles}_collection_movie");
        $this->db->query("DROP INDEX {$titles}_collection");
        $this->forge->dropColumn('titles', ['collection_id', 'collection_checked']);
        $this->forge->dropTable('collections');
    }
}
