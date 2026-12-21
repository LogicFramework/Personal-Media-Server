<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * `recommendations_checked` is 0 for movies and shows matched before the records TMDB
 * recommends beside them were kept (docs/DATABASE.md): the next metadata run looks each up
 * once more, as it did for collections.
 */
final class AddRecommendationsChecked extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE titles ADD COLUMN recommendations_checked INTEGER NOT NULL DEFAULT 0 CHECK (recommendations_checked IN (0, 1))');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE titles DROP COLUMN recommendations_checked');
    }
}
