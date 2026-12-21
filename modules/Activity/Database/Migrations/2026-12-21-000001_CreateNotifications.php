<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Notifications of the header bell (docs/DATABASE.md, Activity): one row per event for the whole
 * server, a new movie or episode or a newer version, and what each account has read. Who is told
 * about a title is decided when the list is read, by what the account may see then.
 */
final class CreateNotifications extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL CHECK (kind IN ('movie', 'episode', 'update')),
                title_id INTEGER NULL REFERENCES titles (id) ON DELETE CASCADE,
                version TEXT NULL CHECK (version IS NULL OR length(version) BETWEEN 1 AND 60),
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CHECK ((kind = 'update') = (version IS NOT NULL) AND (kind = 'update') = (title_id IS NULL))
            )",
        );
        $this->db->query('CREATE UNIQUE INDEX notifications_title ON notifications (title_id)');
        $this->db->query('CREATE UNIQUE INDEX notifications_version ON notifications (version)');
        $this->db->query('CREATE INDEX notifications_created ON notifications (created_at)');
        $this->db->query(
            'CREATE TABLE notification_marks (
                user_id INTEGER PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE,
                read_through INTEGER NOT NULL
            )',
        );
        $this->db->query(
            'CREATE TABLE notification_reads (
                user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                notification_id INTEGER NOT NULL REFERENCES notifications (id) ON DELETE CASCADE,
                PRIMARY KEY (user_id, notification_id)
            )',
        );
        $this->db->query('CREATE INDEX notification_reads_notification ON notification_reads (notification_id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE notification_reads');
        $this->db->query('DROP TABLE notification_marks');
        $this->db->query('DROP TABLE notifications');
    }
}
