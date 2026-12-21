<?php

declare(strict_types=1);

namespace Modules\Discovery\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The suggestions of each profile as the last build left them, when that was, and how many
 * TMDB requests a profile's builds asked for today (docs/DATABASE.md, Discovery).
 */
final class CreateSuggestions extends Migration
{
    public function up(): void
    {
        $this->db->query(
            "CREATE TABLE suggestions (
                profile_id INTEGER NOT NULL REFERENCES profiles (id) ON DELETE CASCADE,
                kind TEXT NOT NULL CHECK (kind IN ('movie', 'show')),
                tmdb_id INTEGER NOT NULL,
                score REAL NOT NULL,
                parts TEXT NOT NULL,
                first_reason TEXT NOT NULL,
                reasons TEXT NOT NULL,
                built_at TEXT NOT NULL,
                PRIMARY KEY (profile_id, kind, tmdb_id)
            )",
        );
        $this->db->query('CREATE INDEX suggestions_order ON suggestions (profile_id, score DESC)');
        $this->db->query(
            'CREATE TABLE discovery_builds (
                profile_id INTEGER PRIMARY KEY REFERENCES profiles (id) ON DELETE CASCADE,
                built_at TEXT NOT NULL
            )',
        );
        $this->db->query(
            'CREATE TABLE discovery_budget (
                profile_id INTEGER PRIMARY KEY REFERENCES profiles (id) ON DELETE CASCADE,
                day TEXT NOT NULL,
                used INTEGER NOT NULL DEFAULT 0
            )',
        );
    }

    public function down(): void
    {
        $this->db->query('DROP TABLE discovery_budget');
        $this->db->query('DROP TABLE discovery_builds');
        $this->db->query('DROP TABLE suggestions');
    }
}
