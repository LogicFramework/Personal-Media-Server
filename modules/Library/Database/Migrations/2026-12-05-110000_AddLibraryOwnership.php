<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Libraries belong to accounts: owner, sharing, and the folders an
 * administrator lets an account build libraries from (LIB-11 to LIB-13).
 */
class AddLibraryOwnership extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Library', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Library', false);
    }
}
