<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * How a person likes the episodes of a show: as a list or a grid, newest or oldest first.
 * Chosen on a show page and used on every show afterwards.
 */
final class AddEpisodePreferences extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE profiles ADD COLUMN episode_view TEXT NOT NULL DEFAULT 'list' CHECK (episode_view IN ('list', 'grid'))");
        $this->db->query("ALTER TABLE profiles ADD COLUMN episode_order TEXT NOT NULL DEFAULT 'desc' CHECK (episode_order IN ('asc', 'desc'))");
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE profiles DROP COLUMN episode_view');
        $this->db->query('ALTER TABLE profiles DROP COLUMN episode_order');
    }
}
