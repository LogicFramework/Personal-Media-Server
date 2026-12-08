<?php

declare(strict_types=1);

namespace Modules\Subtitles\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Subtitles found on the internet (docs/DATABASE.md, Subtitle search): the
 * `downloaded` source of `subtitles`, cached searches and the downloads asked for.
 */
class CreateSubtitleSearch extends Migration
{
    public function up(): void
    {
        SqliteBaseline::up($this->db, 'Subtitles', true);
    }

    public function down(): void
    {
        SqliteBaseline::down($this->db, 'Subtitles', true);
    }
}
