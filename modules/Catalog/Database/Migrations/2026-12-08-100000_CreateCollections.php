<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Movie collections (docs/DATABASE.md): the series a metadata source says movies
 * belong to. A movie belongs to at most one. The row is deleted with its last
 * movie, and a movie's link is cleared with what the source said about it.
 * `collection_checked` is false for movies matched before collections existed,
 * which the next metadata run looks up once more to learn theirs.
 */
class CreateCollections extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Catalog', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Catalog', false);
    }
}
