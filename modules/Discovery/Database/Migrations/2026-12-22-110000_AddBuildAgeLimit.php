<?php

declare(strict_types=1);

namespace Modules\Discovery\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The age limit (PRO-05) a profile's list was built with, as AgeGate::key() writes it; empty for
 * none. A list of another limit is not shown: a new one is built.
 */
final class AddBuildAgeLimit extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE discovery_builds ADD COLUMN age_limit TEXT NOT NULL DEFAULT ''");
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE discovery_builds DROP COLUMN age_limit');
    }
}
