<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Lists a person names themselves, beside Favorites and Watchlist (docs/DATABASE.md, Activity):
 * movies and shows in an order of the owner's, which the owner may let other accounts read.
 * Deleting the person, a title or an account it is shared with leaves nothing behind.
 */
final class CreateCustomLists extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE custom_lists (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                profile_id INTEGER NOT NULL REFERENCES profiles (id) ON DELETE CASCADE,
                name TEXT NOT NULL CHECK (name <> '' AND length(name) <= 100),
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )",
        );
        $this->db->query('CREATE INDEX custom_lists_profile ON custom_lists (profile_id)');
        $this->db->query(
            'CREATE TABLE custom_list_items (
                list_id INTEGER NOT NULL REFERENCES custom_lists (id) ON DELETE CASCADE,
                title_id INTEGER NOT NULL REFERENCES titles (id) ON DELETE CASCADE,
                position INTEGER NOT NULL,
                added_at TEXT NOT NULL,
                PRIMARY KEY (list_id, title_id)
            )',
        );
        $this->db->query('CREATE INDEX custom_list_items_title ON custom_list_items (title_id)');
        $this->db->query(
            'CREATE TABLE custom_list_shares (
                list_id INTEGER NOT NULL REFERENCES custom_lists (id) ON DELETE CASCADE,
                user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                PRIMARY KEY (list_id, user_id)
            )',
        );
        $this->db->query('CREATE INDEX custom_list_shares_user ON custom_list_shares (user_id)');
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE custom_list_shares');
        $this->db->query('DROP TABLE custom_list_items');
        $this->db->query('DROP TABLE custom_lists');
    }
}
