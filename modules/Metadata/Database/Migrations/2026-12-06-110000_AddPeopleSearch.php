<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Search by actor (BRW-02), with the folding function and extensions the
 * catalog's search migration created.
 */
class AddPeopleSearch extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Metadata', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Metadata', false);
    }
}
