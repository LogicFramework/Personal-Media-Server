<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The plot an NFO file gives a movie or show (REC-08), kept beside recognized_name: it is
 * shown while no source describes the title, and returns when what a source said is forgotten.
 */
final class AddRecognizedOverview extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE titles ADD COLUMN recognized_overview TEXT');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE titles DROP COLUMN recognized_overview');
    }
}
