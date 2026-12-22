<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The content rating of an NFO file (REC-08, PRO-05), as written in it. Movie and show NFO files
 * read before this existed are made to look changed, so that the next scan reads them once more.
 */
final class AddNfoContentRating extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE media_nfo ADD COLUMN content_rating TEXT');
        $this->db->query("UPDATE media_nfo SET modified_epoch = -1 WHERE kind IN ('movie', 'tvshow')");
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE media_nfo DROP COLUMN content_rating');
    }
}
