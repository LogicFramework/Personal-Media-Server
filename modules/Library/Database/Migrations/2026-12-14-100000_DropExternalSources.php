<?php

declare(strict_types=1);

namespace Modules\Library\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The optional external sources module was removed on 2026-12-09 (owner's decision), so its tables
 * go too: sources, their items, rules, AI providers and requests, scan runs, followed shows
 * and download tasks. Nothing outside those tables pointed at them. This cannot be undone.
 */
final class DropExternalSources extends Migration
{
    private const TABLES = [
        'series_follows', 'tracked_episodes', 'tracked_series', 'download_tasks', 'source_scan_runs',
        'ai_requests', 'page_samples', 'extraction_rule_sets', 'external_items', 'external_sources',
        'ai_providers', 'source_hosts',
    ];

    public function up(): void
    {
        $this->db->query('PRAGMA foreign_keys = OFF');

        foreach (self::TABLES as $table) {
            $this->db->query('DROP TABLE IF EXISTS "' . $table . '"');
        }

        $this->db->query('PRAGMA foreign_keys = ON');
    }

    public function down(): void
    {
        // The data is gone; the module is gone too.
    }
}
