<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Every list is limited to the libraries an account sees, and deleting a library
 * deletes its titles: both looked through all titles of a kind, or all titles.
 */
class AddTitleLibraryIndex extends Migration
{
    public function up(): void
    {
        $this->db->query('CREATE INDEX titles_library ON titles (library_id, kind)');
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX IF EXISTS titles_library');
    }
}
