<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * What TMDB says about a show followed from a source: its picture, summary and year, so it
 * can be listed like the shows of the library. SQLite only (ADR-18).
 */
final class AddSeriesArtwork extends Migration
{
    private const COLUMNS = ['poster_name' => 'TEXT', 'overview' => 'TEXT', 'year' => 'INTEGER', 'tmdb_checked_at' => 'TEXT'];

    public function up(): void
    {
        $have = array_column($this->db->query('PRAGMA table_info(tracked_series)')->getResultArray(), 'name');

        foreach (self::COLUMNS as $column => $type) {
            if (! in_array($column, $have, true)) {
                $this->db->query("ALTER TABLE tracked_series ADD COLUMN {$column} {$type}");
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            $this->db->query("ALTER TABLE tracked_series DROP COLUMN {$column}");
        }
    }
}
