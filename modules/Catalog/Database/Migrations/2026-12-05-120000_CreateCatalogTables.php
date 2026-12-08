<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Titles and the files that play them (docs/DATABASE.md). The columns filled by
 * TMDB arrive with it, the search index with search.
 */
class CreateCatalogTables extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Catalog', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Catalog', true);
    }
}
