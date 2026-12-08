<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Libraries, folders, media files, streams, subtitles and scan runs (docs/DATABASE.md).
 */
class CreateLibraryTables extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Library', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Library', true);
    }
}
