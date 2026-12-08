-- SQLite baseline of the Identity module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE ci_sessions (
    id TEXT NOT NULL PRIMARY KEY,
    ip_address TEXT NOT NULL,
    timestamp INTEGER NOT NULL DEFAULT 0,
    data TEXT NOT NULL DEFAULT ''
);

CREATE INDEX ci_sessions_timestamp ON ci_sessions ("timestamp");

CREATE TABLE profiles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    avatar TEXT NOT NULL,
    pin_hash TEXT,
    pin_failed_attempts INTEGER NOT NULL DEFAULT 0,
    pin_lockouts INTEGER NOT NULL DEFAULT 0,
    pin_locked_until TEXT,
    locale TEXT NOT NULL DEFAULT 'en',
    preferred_audio_lang TEXT,
    preferred_subtitle_lang TEXT,
    subtitle_mode TEXT NOT NULL DEFAULT 'off',
    view_mode TEXT NOT NULL DEFAULT 'grid',
    autoplay_next INTEGER NOT NULL DEFAULT 1 CHECK (autoplay_next IN (0, 1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT profiles_name_check CHECK (((length(name) >= 1) AND (length(name) <= 30))),
    CONSTRAINT profiles_subtitle_mode_check CHECK ((subtitle_mode IN ('off', 'forced', 'always'))),
    CONSTRAINT profiles_view_mode_check CHECK ((view_mode IN ('grid', 'list'))),
    CONSTRAINT profiles_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX profiles_user_name ON profiles (user_id, lower(name));

CREATE TABLE audit_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    profile_id INTEGER,
    event TEXT NOT NULL,
    ip TEXT,
    context TEXT NOT NULL DEFAULT '{}' CHECK (json_valid(context)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT audit_events_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE SET NULL,
    CONSTRAINT audit_events_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX audit_events_created_at ON audit_events (created_at);
