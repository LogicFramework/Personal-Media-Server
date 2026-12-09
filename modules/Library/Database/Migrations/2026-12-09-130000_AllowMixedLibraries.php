<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

/**
 * A library may hold movies and shows together ("mixed"): the kind check allows it.
 *
 * SQLite cannot change a CHECK constraint, so the table is rebuilt, the way the SQLite
 * documentation prescribes. Foreign keys must be off meanwhile, or dropping the old table
 * would delete the folders and files of every library with it.
 */
final class AllowMixedLibraries extends Migration
{
    public function up(): void
    {
        $this->rebuild("'movies', 'shows', 'mixed'");
    }

    public function down(): void
    {
        $this->db->query("UPDATE libraries SET kind = 'movies' WHERE kind = 'mixed'");
        $this->rebuild("'movies', 'shows'");
    }

    private function rebuild(string $kinds): void
    {
        $current = (string) ($this->db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'libraries'")->getRow()->sql ?? '');

        if ($current === '' || str_contains($current, "IN ({$kinds})")) {
            return;
        }

        $this->db->query('PRAGMA foreign_keys = OFF');

        if ((int) ($this->db->query('PRAGMA foreign_keys')->getRow()->foreign_keys ?? 0) !== 0) {
            throw new RuntimeException('Foreign keys cannot be turned off here; run the migration outside a transaction.');
        }

        $columns = 'id, name, kind, enabled, scan_interval_minutes, last_scanned_at, created_at, updated_at, owner_user_id, shared_all';
        $create  = preg_replace(
            ['/CREATE TABLE "?libraries"?/i', "/kind IN \([^)]*\)/"],
            ['CREATE TABLE libraries_rebuilt', "kind IN ({$kinds})"],
            $current,
        );

        $this->db->query('DROP TABLE IF EXISTS libraries_rebuilt');
        $this->db->query((string) $create);
        $this->db->query("INSERT INTO libraries_rebuilt ({$columns}) SELECT {$columns} FROM libraries");
        $this->db->query('DROP TABLE libraries');
        $this->db->query('ALTER TABLE libraries_rebuilt RENAME TO libraries');
        $this->db->query('CREATE UNIQUE INDEX libraries_owner_name ON libraries (COALESCE(owner_user_id, 0), lower(name))');
        $this->db->query('PRAGMA foreign_keys = ON');
    }
}
