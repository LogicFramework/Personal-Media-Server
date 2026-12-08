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
        SqliteBaseline::up($this->db, 'Metadata', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Metadata', true);
    }
}
