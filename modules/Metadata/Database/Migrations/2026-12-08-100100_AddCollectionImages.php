<?php

declare(strict_types=1);

namespace Modules\Metadata\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * A picture belongs to a title or to a collection (docs/DATABASE.md), so that
 * collections are downloaded, kept and expired like every other picture.
 */
class AddCollectionImages extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Metadata', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Metadata', false);
    }
}
