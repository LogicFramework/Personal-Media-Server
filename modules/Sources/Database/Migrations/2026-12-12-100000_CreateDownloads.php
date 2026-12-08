<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Downloads of authorized sources (EXT-13; docs/DATABASE.md, External sources) and the
 * method that found each item, which decides whether its address may be used without
 * an administrator's approval.
 */
class CreateDownloads extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Sources', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Sources', false);
    }
}
