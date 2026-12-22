<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * A movie or show NFO without any record number no longer names a title when its title reads
 * like a release name (REC-08). Such files read before are made to look changed, so that the
 * next scan reads them once more and links the videos that use them again. Nothing else changes.
 */
final class RereadNfoWithoutIds extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "UPDATE media_nfo SET modified_epoch = -1
             WHERE kind IN ('movie', 'tvshow') AND tmdb_id IS NULL AND imdb_id IS NULL AND tvdb_id IS NULL",
        );
    }

    public function down(): void
    {
        // Reading a file once more loses nothing.
    }
}
