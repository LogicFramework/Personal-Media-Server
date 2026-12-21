<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Which shape a person's stored filmography has (MetadataRepository::FILMOGRAPHY_VERSION). One
 * stored before the billing position and the candidate records were kept counts as missing, so
 * the next lookup of that person fetches it again.
 */
final class AddFilmographyVersion extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE people ADD COLUMN filmography_version INTEGER NOT NULL DEFAULT 0');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE people DROP COLUMN filmography_version');
    }
}
