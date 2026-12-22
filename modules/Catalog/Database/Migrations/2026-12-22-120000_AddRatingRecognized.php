<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Whether the content rating shown is the one of an NFO file (REC-08, PRO-05). Comparing the two
 * took TMDB's rating for the file's when they were the same. For titles stored before, equal
 * still counts as the file's; the next answer of TMDB settles it.
 */
final class AddRatingRecognized extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE titles ADD COLUMN rating_recognized INTEGER NOT NULL DEFAULT 0 CHECK (rating_recognized IN (0, 1))');
        $this->db->query(
            'UPDATE titles SET rating_recognized = 1
             WHERE recognized_rating IS NOT NULL AND content_rating IS recognized_rating AND rating_age IS recognized_rating_age',
        );
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE titles DROP COLUMN rating_recognized');
    }
}
