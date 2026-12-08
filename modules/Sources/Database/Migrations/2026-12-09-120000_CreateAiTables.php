<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * AI providers (keys encrypted) and the record of every request: provider, purpose,
 * tokens, estimated cost and outcome. Prompts, pages and answers are not stored
 * (docs/DATABASE.md, External sources).
 */
class CreateAiTables extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Sources', false);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Sources', false);
    }
}
