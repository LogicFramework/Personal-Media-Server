<?php

declare(strict_types=1);

namespace Modules\Activity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The server-wide viewing statistics read a year of history of everyone: by end time, with the
 * start time beside it, so that the length of each viewing is read from the index alone.
 */
final class AddHistoryEndedIndex extends Migration
{
    public function up(): void
    {
        $this->db->query('CREATE INDEX watch_history_ended ON watch_history (ended_at, started_at)');
    }

    public function down(): void
    {
        $this->db->query('DROP INDEX watch_history_ended');
    }
}
