<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Search that tolerates typos and accents (BRW-01): the SQLite functions
 * `pms_fold` and `pms_word_similar` (T10.4) need no schema.
 */
class AddTitleSearch extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Catalog', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Catalog', false);
    }
}
