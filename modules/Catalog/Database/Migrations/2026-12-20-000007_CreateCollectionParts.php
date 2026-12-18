<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The movies TMDB says a collection is made of, so that a collection page can name the
 * released ones that are not on the server. Dates are `YYYY-MM-DD`. Collections are asked
 * once more for theirs.
 */
final class CreateCollectionParts extends Migration
{
    public function up(): void
    {
        $this->db->query(
            'CREATE TABLE collection_parts (
                collection_id INTEGER NOT NULL REFERENCES collections (id) ON DELETE CASCADE,
                tmdb_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                release_date TEXT,
                PRIMARY KEY (collection_id, tmdb_id)
            )',
        );
        $this->db->query('UPDATE collections SET details_fetched_at = NULL, details_attempted_at = NULL');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE collection_parts');
    }
}
