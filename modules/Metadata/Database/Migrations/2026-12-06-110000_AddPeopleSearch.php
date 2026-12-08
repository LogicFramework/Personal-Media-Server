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
        if (SqliteBaseline::up($this->db, 'Metadata', false)) {
            return;
        }

        $people = $this->db->prefixTable('people');

        $this->db->query("CREATE INDEX {$people}_search ON {$people} USING gin (public.pms_fold(name) public.gin_trgm_ops)");
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Metadata', false)) {
            return;
        }

        $this->db->query('DROP INDEX IF EXISTS ' . $this->db->prefixTable('people') . '_search');
    }
}
