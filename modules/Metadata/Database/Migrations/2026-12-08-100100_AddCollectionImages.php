<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * A picture belongs to a title or to a collection (docs/DATABASE.md), so that
 * collections are downloaded, kept and expired like every other picture.
 */
class AddCollectionImages extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Metadata', false)) {
            return;
        }

        $images      = $this->db->prefixTable('images');
        $collections = $this->db->prefixTable('collections');

        $this->db->query(<<<SQL
            ALTER TABLE {$images}
                ALTER COLUMN title_id DROP NOT NULL,
                ADD COLUMN collection_id bigint REFERENCES {$collections} (id) ON DELETE CASCADE,
                ADD CONSTRAINT {$images}_owner CHECK ((title_id IS NULL) <> (collection_id IS NULL)),
                ADD CONSTRAINT {$images}_collection_kind CHECK (collection_id IS NULL OR kind IN ('poster', 'backdrop')),
                ADD CONSTRAINT {$images}_collection_unique UNIQUE (collection_id, kind)
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Metadata', false)) {
            return;
        }

        $images = $this->db->prefixTable('images');

        $this->db->query("DELETE FROM {$images} WHERE collection_id IS NOT NULL");
        $this->db->query(<<<SQL
            ALTER TABLE {$images}
                DROP CONSTRAINT {$images}_owner,
                DROP CONSTRAINT {$images}_collection_kind,
                DROP CONSTRAINT {$images}_collection_unique,
                DROP COLUMN collection_id,
                ALTER COLUMN title_id SET NOT NULL
            SQL);
    }
}
