-- SQLite baseline of the Sources module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE external_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    base_url TEXT NOT NULL,
    allowed_hosts TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(allowed_hosts)),
    download_hosts TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(download_hosts)),
    enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0, 1)),
    method TEXT,
    method_config TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(method_config)),
    scan_interval_minutes INTEGER NOT NULL DEFAULT 720,
    next_scan_at TEXT,
    status TEXT NOT NULL DEFAULT 'ok',
    terms_confirmed_by INTEGER,
    terms_confirmed_at TEXT,
    ai_allowed INTEGER NOT NULL DEFAULT 0 CHECK (ai_allowed IN (0, 1)),
    download_authorized INTEGER NOT NULL DEFAULT 0 CHECK (download_authorized IN (0, 1)),
    authorization_basis TEXT,
    authorized_by INTEGER,
    authorized_at TEXT,
    credentials_encrypted TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    consecutive_bad_runs INTEGER NOT NULL DEFAULT 0,
    regeneration_attempts INTEGER NOT NULL DEFAULT 0,
    regeneration_cooldown_until TEXT,
    auto_activate INTEGER NOT NULL DEFAULT 0 CHECK (auto_activate IN (0, 1)),
    last_item_count INTEGER NOT NULL DEFAULT 0,
    last_scan_at TEXT,
    ai_provider_id INTEGER,
    CONSTRAINT external_sources_consecutive_bad_runs_check CHECK ((consecutive_bad_runs >= 0)),
    CONSTRAINT external_sources_last_item_count_check CHECK ((last_item_count >= 0)),
    CONSTRAINT external_sources_method_check CHECK ((method IN ('api', 'wordpress', 'feed', 'structured', 'rules'))),
    CONSTRAINT external_sources_regeneration_attempts_check CHECK ((regeneration_attempts >= 0)),
    CONSTRAINT external_sources_scan_interval_minutes_check CHECK ((scan_interval_minutes >= 60)),
    CONSTRAINT external_sources_status_check CHECK ((status IN ('ok', 'degraded', 'blocked', 'needs_attention'))),
    CONSTRAINT external_sources_ai_provider_id_fkey FOREIGN KEY (ai_provider_id) REFERENCES ai_providers(id) ON DELETE SET NULL,
    CONSTRAINT external_sources_authorized_by_fkey FOREIGN KEY (authorized_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT external_sources_terms_confirmed_by_fkey FOREIGN KEY (terms_confirmed_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE source_hosts (
    host TEXT NOT NULL,
    last_request_at INTEGER NOT NULL DEFAULT 0,
    day TEXT NOT NULL DEFAULT '',
    day_requests INTEGER NOT NULL DEFAULT 0,
    not_before INTEGER NOT NULL DEFAULT 0,
    blocked_reason TEXT,
    robots_text TEXT,
    robots_fetched_at INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (host)
);

CREATE TABLE external_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    kind TEXT NOT NULL,
    external_key TEXT NOT NULL,
    name TEXT NOT NULL,
    season_number INTEGER,
    episode_number INTEGER,
    published_at TEXT,
    canonical_url TEXT NOT NULL,
    enclosure_url TEXT,
    series_id INTEGER,
    match_status TEXT NOT NULL DEFAULT 'pending',
    first_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    found_by TEXT,
    CONSTRAINT external_items_episode_number_check CHECK ((episode_number >= 0)),
    CONSTRAINT external_items_found_by_check CHECK ((found_by IN ('api', 'wordpress', 'feed', 'structured', 'rules'))),
    CONSTRAINT external_items_kind_check CHECK ((kind IN ('movie', 'show', 'season', 'episode'))),
    CONSTRAINT external_items_match_status_check CHECK ((match_status IN ('pending', 'matched', 'review', 'ignored'))),
    CONSTRAINT external_items_season_number_check CHECK ((season_number >= 0)),
    CONSTRAINT external_items_series FOREIGN KEY (series_id) REFERENCES tracked_series(id) ON DELETE SET NULL,
    CONSTRAINT external_items_source_id_fkey FOREIGN KEY (source_id) REFERENCES external_sources(id) ON DELETE CASCADE,
    CONSTRAINT external_items_source_id_external_key_key UNIQUE (source_id, external_key)
);

CREATE INDEX external_items_published ON external_items (source_id, published_at DESC);

CREATE TABLE extraction_rule_sets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    page_type TEXT NOT NULL,
    version INTEGER NOT NULL,
    schema_version INTEGER NOT NULL,
    rules TEXT NOT NULL CHECK (json_valid(rules)),
    origin TEXT NOT NULL,
    status TEXT NOT NULL,
    validation_report TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(validation_report)),
    structure_fingerprint TEXT,
    ai_request_id INTEGER,
    approved_by INTEGER,
    activated_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT extraction_rule_sets_origin_check CHECK ((origin IN ('ai', 'manual'))),
    CONSTRAINT extraction_rule_sets_status_check CHECK ((status IN ('candidate', 'active', 'degraded', 'retired', 'rejected'))),
    CONSTRAINT extraction_rule_sets_ai_request FOREIGN KEY (ai_request_id) REFERENCES ai_requests(id) ON DELETE SET NULL,
    CONSTRAINT extraction_rule_sets_approved_by_fkey FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT extraction_rule_sets_source_id_fkey FOREIGN KEY (source_id) REFERENCES external_sources(id) ON DELETE CASCADE,
    CONSTRAINT extraction_rule_sets_source_id_page_type_version_key UNIQUE (source_id, page_type, version)
);

CREATE UNIQUE INDEX extraction_rule_sets_active ON extraction_rule_sets (source_id, page_type) WHERE (status IN ('active', 'degraded'));

CREATE TABLE page_samples (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    page_type TEXT NOT NULL,
    url TEXT NOT NULL,
    content_reduced TEXT NOT NULL,
    fetched_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT page_samples_source_id_fkey FOREIGN KEY (source_id) REFERENCES external_sources(id) ON DELETE CASCADE,
    CONSTRAINT page_samples_source_id_page_type_url_key UNIQUE (source_id, page_type, url)
);

CREATE TABLE ai_providers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL,
    label TEXT NOT NULL,
    base_url TEXT,
    model TEXT NOT NULL,
    api_key_encrypted TEXT,
    enabled INTEGER NOT NULL DEFAULT 0 CHECK (enabled IN (0, 1)),
    input_price REAL NOT NULL DEFAULT 0,
    output_price REAL NOT NULL DEFAULT 0,
    currency TEXT NOT NULL DEFAULT 'USD',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ai_providers_input_price_check CHECK ((input_price >= (0))),
    CONSTRAINT ai_providers_kind_check CHECK ((kind IN ('openai', 'anthropic', 'gemini', 'deepseek', 'ollama', 'openai_compatible'))),
    CONSTRAINT ai_providers_output_price_check CHECK ((output_price >= (0)))
);

CREATE TABLE ai_requests (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    provider_id INTEGER,
    source_id INTEGER,
    purpose TEXT NOT NULL,
    status TEXT NOT NULL,
    input_tokens INTEGER NOT NULL DEFAULT 0,
    output_tokens INTEGER NOT NULL DEFAULT 0,
    estimated_cost REAL NOT NULL DEFAULT 0,
    error TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT ai_requests_status_check CHECK ((status IN ('ok', 'failed'))),
    CONSTRAINT ai_requests_provider_id_fkey FOREIGN KEY (provider_id) REFERENCES ai_providers(id) ON DELETE SET NULL,
    CONSTRAINT ai_requests_source_id_fkey FOREIGN KEY (source_id) REFERENCES external_sources(id) ON DELETE SET NULL
);

CREATE INDEX ai_requests_created ON ai_requests (created_at);

CREATE INDEX ai_requests_source ON ai_requests (source_id, created_at);

CREATE TABLE source_scan_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    rule_set_id INTEGER,
    status TEXT NOT NULL DEFAULT 'running',
    method TEXT,
    items_found INTEGER NOT NULL DEFAULT 0,
    items_added INTEGER NOT NULL DEFAULT 0,
    message TEXT,
    started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at TEXT,
    CONSTRAINT source_scan_runs_status_check CHECK ((status IN ('running', 'ok', 'bad', 'error', 'blocked'))),
    CONSTRAINT source_scan_runs_rule_set_id_fkey FOREIGN KEY (rule_set_id) REFERENCES extraction_rule_sets(id) ON DELETE SET NULL,
    CONSTRAINT source_scan_runs_source_id_fkey FOREIGN KEY (source_id) REFERENCES external_sources(id) ON DELETE CASCADE
);

CREATE INDEX source_scan_runs_source ON source_scan_runs (source_id, started_at DESC);

CREATE TABLE tracked_series (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title_id INTEGER,
    name TEXT NOT NULL,
    search_name TEXT NOT NULL,
    tmdb_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT tracked_series_name_check CHECK (((length(name) >= 1) AND (length(name) <= 200))),
    CONSTRAINT tracked_series_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE SET NULL
);

CREATE INDEX tracked_series_search ON tracked_series (search_name);

CREATE UNIQUE INDEX tracked_series_title ON tracked_series (title_id) WHERE (title_id IS NOT NULL);

CREATE TABLE tracked_episodes (
    series_id INTEGER NOT NULL,
    season_number INTEGER NOT NULL,
    episode_number INTEGER NOT NULL,
    air_date TEXT,
    published_at TEXT,
    title_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (series_id, season_number, episode_number),
    CONSTRAINT tracked_episodes_episode_number_check CHECK ((episode_number >= 0)),
    CONSTRAINT tracked_episodes_season_number_check CHECK ((season_number >= 0)),
    CONSTRAINT tracked_episodes_series_id_fkey FOREIGN KEY (series_id) REFERENCES tracked_series(id) ON DELETE CASCADE,
    CONSTRAINT tracked_episodes_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE SET NULL
);

CREATE TABLE series_follows (
    profile_id INTEGER NOT NULL,
    series_id INTEGER NOT NULL,
    include_specials INTEGER NOT NULL DEFAULT 0 CHECK (include_specials IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (profile_id, series_id),
    CONSTRAINT series_follows_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
    CONSTRAINT series_follows_series_id_fkey FOREIGN KEY (series_id) REFERENCES tracked_series(id) ON DELETE CASCADE
);

CREATE INDEX series_follows_series ON series_follows (series_id);

CREATE TABLE download_tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL,
    external_item_id INTEGER NOT NULL,
    url TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'queued',
    requires_approval INTEGER NOT NULL DEFAULT 0 CHECK (requires_approval IN (0, 1)),
    approved_by INTEGER,
    approved_at TEXT,
    expected_sha256 TEXT,
    size_bytes INTEGER,
    sha256 TEXT,
    destination_path TEXT,
    error TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_at TEXT,
    finished_at TEXT,
    CONSTRAINT download_tasks_expected_sha256_check CHECK ((length(expected_sha256) = 64 AND expected_sha256 NOT GLOB '*[^0-9a-f]*')),
    CONSTRAINT download_tasks_size_bytes_check CHECK ((size_bytes >= 0)),
    CONSTRAINT download_tasks_status_check CHECK ((status IN ('awaiting_approval', 'queued', 'running', 'completed', 'failed', 'refused'))),
    CONSTRAINT download_tasks_approved_by_fkey FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT download_tasks_external_item_id_fkey FOREIGN KEY (external_item_id) REFERENCES external_items(id) ON DELETE CASCADE,
    CONSTRAINT download_tasks_source_id_fkey FOREIGN KEY (source_id) REFERENCES external_sources(id) ON DELETE CASCADE,
    CONSTRAINT download_tasks_external_item_id_key UNIQUE (external_item_id)
);

CREATE INDEX download_tasks_status ON download_tasks (status);
