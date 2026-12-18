<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Whether a person listens with the player's night mode, which evens out loudness in the browser.
 * Remembered on the profile so that it follows them to every device; nothing else is kept.
 */
final class AddNightAudio extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE profiles ADD COLUMN night_audio INTEGER NOT NULL DEFAULT 0 CHECK (night_audio IN (0, 1))');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE profiles DROP COLUMN night_audio');
    }
}
