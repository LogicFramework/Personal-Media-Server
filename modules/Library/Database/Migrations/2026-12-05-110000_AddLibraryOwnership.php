<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Libraries belong to accounts: owner, sharing, and the folders an
 * administrator lets an account build libraries from (LIB-11 to LIB-13).
 */
class AddLibraryOwnership extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Library', false)) {
            return;
        }

        $libraries = $this->db->prefixTable('libraries');
        $shares    = $this->db->prefixTable('library_shares');
        $grants    = $this->db->prefixTable('account_folders');
        $users     = $this->db->prefixTable(config('Auth')->tables['users']);

        // No owner: a server library, created on the command line.
        // RESTRICT: removing an account must first decide what happens to its libraries.
        $this->db->query("ALTER TABLE {$libraries} ADD COLUMN owner_user_id integer REFERENCES {$users} (id) ON DELETE RESTRICT");
        $this->db->query("ALTER TABLE {$libraries} ADD COLUMN shared_all boolean NOT NULL DEFAULT false");
        $this->db->query("DROP INDEX {$libraries}_name");
        $this->db->query("CREATE UNIQUE INDEX {$libraries}_owner_name ON {$libraries} (COALESCE(owner_user_id, 0), lower(name))");

        $this->db->query(<<<SQL
            CREATE TABLE {$shares} (
                library_id bigint NOT NULL REFERENCES {$libraries} (id) ON DELETE CASCADE,
                user_id integer NOT NULL REFERENCES {$users} (id) ON DELETE CASCADE,
                created_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (library_id, user_id)
            )
            SQL);
        $this->db->query("CREATE INDEX {$shares}_user ON {$shares} (user_id)");

        $this->db->query(<<<SQL
            CREATE TABLE {$grants} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                user_id integer NOT NULL REFERENCES {$users} (id) ON DELETE CASCADE,
                root_key text NOT NULL,
                relative_path text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (user_id, root_key, relative_path)
            )
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Library', false)) {
            return;
        }

        $libraries = $this->db->prefixTable('libraries');

        // Two accounts may have used the same name; without owners it must be unique again.
        $this->db->query(
            "UPDATE {$libraries} AS l SET name = left(name, 80) || ' (' || id || ')'
             WHERE EXISTS (SELECT 1 FROM {$libraries} AS o WHERE lower(o.name) = lower(l.name) AND o.id < l.id)",
        );

        $this->forge->dropTable('account_folders');
        $this->forge->dropTable('library_shares');
        $this->db->query("DROP INDEX {$libraries}_owner_name");
        $this->db->query("ALTER TABLE {$libraries} DROP COLUMN shared_all");
        $this->db->query("ALTER TABLE {$libraries} DROP COLUMN owner_user_id");
        $this->db->query("CREATE UNIQUE INDEX {$libraries}_name ON {$libraries} (lower(name))");
    }
}
