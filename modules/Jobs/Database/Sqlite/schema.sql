-- SQLite baseline of the Jobs module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    queue TEXT NOT NULL DEFAULT 'default',
    type TEXT NOT NULL,
    payload TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(payload)),
    status TEXT NOT NULL DEFAULT 'queued',
    priority INTEGER NOT NULL DEFAULT 0,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    available_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reservation TEXT,
    reserved_at TEXT,
    heartbeat_at TEXT,
    cancel_requested_at TEXT,
    progress INTEGER NOT NULL DEFAULT 0,
    dedupe_key TEXT,
    error TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note TEXT,
    CONSTRAINT jobs_attempts_check CHECK ((attempts >= 0)),
    CONSTRAINT jobs_max_attempts_check CHECK ((max_attempts > 0)),
    CONSTRAINT jobs_progress_check CHECK (((progress >= 0) AND (progress <= 100))),
    CONSTRAINT jobs_status_check CHECK ((status IN ('queued', 'running', 'done', 'failed', 'cancelled')))
);

CREATE INDEX jobs_dedupe ON jobs (dedupe_key, id) WHERE (dedupe_key IS NOT NULL);

CREATE UNIQUE INDEX jobs_dedupe_active ON jobs (dedupe_key) WHERE ((dedupe_key IS NOT NULL) AND (status IN ('queued', 'running')));

CREATE INDEX jobs_reserve ON jobs (queue, priority DESC, available_at, id) WHERE (status = 'queued');

CREATE INDEX jobs_status_updated ON jobs (status, updated_at);
