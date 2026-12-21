<?php

declare(strict_types=1);

namespace Modules\Access\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * A member's highest allowed age rating (PRO-05), beside the other limits: none by default, and
 * titles without a rating allowed unless the administrator says otherwise.
 */
final class AddAgeLimits extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE account_access ADD COLUMN max_age INTEGER CHECK (max_age IS NULL OR max_age BETWEEN 0 AND 18)');
        $this->db->query('ALTER TABLE account_access ADD COLUMN allow_unrated INTEGER NOT NULL DEFAULT 1');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE account_access DROP COLUMN allow_unrated');
        $this->db->query('ALTER TABLE account_access DROP COLUMN max_age');
    }
}
