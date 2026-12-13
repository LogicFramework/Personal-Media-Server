<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What members ask the administrator to add ("I would like to watch ..."). A request goes with its
 * account; nothing here refers to a media file.
 */
class CreateTitleRequests extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE title_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                text VARCHAR(200) NOT NULL,
                status VARCHAR(10) NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done', 'declined')),
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )",
        );
        $this->db->query('CREATE INDEX title_requests_user ON title_requests (user_id, id)');
        $this->db->query('CREATE INDEX title_requests_status ON title_requests (status, id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE title_requests');
    }
}
