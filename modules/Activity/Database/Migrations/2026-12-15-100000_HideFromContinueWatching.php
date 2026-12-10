<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * A profile can take a movie or show off "Continue watching" (docs/DATABASE.md,
 * Activity): its progress rows are marked, nothing is deleted, and playing one
 * again clears its mark.
 */
class HideFromContinueWatching extends Migration
{
    public function up(): void
    {
        $this->db->query(
            'ALTER TABLE playback_progress ADD COLUMN continue_hidden INTEGER NOT NULL DEFAULT 0 CHECK (continue_hidden IN (0, 1))',
        );
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE playback_progress DROP COLUMN continue_hidden');
    }
}
