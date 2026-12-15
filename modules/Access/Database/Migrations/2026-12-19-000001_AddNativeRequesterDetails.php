<?php

declare(strict_types=1);

namespace Modules\Access\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Where and when an app asked for a browser-assisted sign-in, shown to whoever is asked to
 * approve it. Times are Unix seconds.
 */
final class AddNativeRequesterDetails extends Migration
{
    public function up(): void
    {
        // Requests live ten minutes; one that was open during the update is simply started again.
        $this->db->query('DELETE FROM native_authorizations');
        $this->db->query('ALTER TABLE native_authorizations ADD COLUMN ip TEXT');
        $this->db->query('ALTER TABLE native_authorizations ADD COLUMN created_at INTEGER');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE native_authorizations DROP COLUMN ip');
        $this->db->query('ALTER TABLE native_authorizations DROP COLUMN created_at');
    }
}
