<?php

declare(strict_types=1);

namespace Modules\Jobs\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * A short note on what a running job is doing ("reading|340|1017"), written with
 * its heartbeat and shown to administrators.
 */
final class AddJobNote extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('jobs') . ' ADD COLUMN note text NULL');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE ' . $this->db->prefixTable('jobs') . ' DROP COLUMN note');
    }
}
