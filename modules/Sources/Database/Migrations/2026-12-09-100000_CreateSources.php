<?php

declare(strict_types=1);

namespace Modules\Sources\Database\Migrations;

use App\Database\SqliteBaseline;
use CodeIgniter\Database\Migration;

/**
 * Sources, what they published and what the fetcher remembers about their hosts
 * (docs/DATABASE.md, External sources). The tables stay empty and unused while
 * the module is switched off.
 */
class CreateSources extends Migration
{
    public function up(): void
    {
        if (SqliteBaseline::up($this->db, 'Sources', true)) {
            return;
        }

        $sources = $this->db->prefixTable('external_sources');
        $items   = $this->db->prefixTable('external_items');
        $hosts   = $this->db->prefixTable('source_hosts');
        $users   = $this->db->prefixTable(config('Auth')->tables['users']);

        $this->db->query(<<<SQL
            CREATE TABLE {$sources} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                name text NOT NULL,
                base_url text NOT NULL,
                allowed_hosts jsonb NOT NULL DEFAULT '[]',
                download_hosts jsonb NOT NULL DEFAULT '[]',
                enabled boolean NOT NULL DEFAULT false,
                method text CHECK (method IN ('api', 'wordpress', 'feed', 'structured', 'rules')),
                method_config jsonb NOT NULL DEFAULT '{}',
                scan_interval_minutes integer NOT NULL DEFAULT 720 CHECK (scan_interval_minutes >= 60),
                next_scan_at timestamptz,
                status text NOT NULL DEFAULT 'ok' CHECK (status IN ('ok', 'degraded', 'blocked', 'needs_attention')),
                terms_confirmed_by integer REFERENCES {$users} (id) ON DELETE SET NULL,
                terms_confirmed_at timestamptz,
                ai_allowed boolean NOT NULL DEFAULT false,
                download_authorized boolean NOT NULL DEFAULT false,
                authorization_basis text,
                authorized_by integer REFERENCES {$users} (id) ON DELETE SET NULL,
                authorized_at timestamptz,
                credentials_encrypted text,
                created_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);

        $this->db->query(<<<SQL
            CREATE TABLE {$items} (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                source_id bigint NOT NULL REFERENCES {$sources} (id) ON DELETE CASCADE,
                kind text NOT NULL CHECK (kind IN ('movie', 'show', 'season', 'episode')),
                external_key text NOT NULL,
                name text NOT NULL,
                season_number integer CHECK (season_number >= 0),
                episode_number integer CHECK (episode_number >= 0),
                published_at timestamptz,
                canonical_url text NOT NULL,
                enclosure_url text,
                series_id bigint,
                match_status text NOT NULL DEFAULT 'pending' CHECK (match_status IN ('pending', 'matched', 'review', 'ignored')),
                first_seen_at timestamptz NOT NULL DEFAULT now(),
                last_seen_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (source_id, external_key)
            )
            SQL);
        $this->db->query("CREATE INDEX {$items}_published ON {$items} (source_id, published_at DESC)");

        $this->db->query(<<<SQL
            CREATE TABLE {$hosts} (
                host text PRIMARY KEY,
                last_request_at bigint NOT NULL DEFAULT 0,
                day text NOT NULL DEFAULT '',
                day_requests integer NOT NULL DEFAULT 0,
                not_before bigint NOT NULL DEFAULT 0,
                blocked_reason text,
                robots_text text,
                robots_fetched_at bigint NOT NULL DEFAULT 0
            )
            SQL);
    }

    public function down(): void
    {
        if (SqliteBaseline::down($this->db, 'Sources', true)) {
            return;
        }

        foreach (['source_hosts', 'external_items', 'external_sources'] as $table) {
            $this->db->query('DROP TABLE IF EXISTS ' . $this->db->prefixTable($table));
        }
    }
}
