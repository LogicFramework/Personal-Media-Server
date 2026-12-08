-- SQLite baseline of the Subtitles module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE subtitle_searches (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    media_file_id INTEGER NOT NULL,
    provider TEXT NOT NULL,
    language TEXT NOT NULL,
    query TEXT NOT NULL CHECK (json_valid(query)),
    status TEXT NOT NULL,
    error_code TEXT,
    results TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(results)),
    requested_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fetched_at TEXT,
    CONSTRAINT subtitle_searches_status_check CHECK ((status IN ('pending', 'ready', 'failed'))),
    CONSTRAINT subtitle_searches_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    CONSTRAINT subtitle_searches_media_file_id_provider_language_key UNIQUE (media_file_id, provider, language)
);

CREATE TABLE subtitle_downloads (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    media_file_id INTEGER NOT NULL,
    profile_id INTEGER,
    provider TEXT NOT NULL,
    candidate_id TEXT NOT NULL,
    language TEXT NOT NULL,
    candidate TEXT NOT NULL CHECK (json_valid(candidate)),
    status TEXT NOT NULL,
    error_code TEXT,
    subtitle_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT subtitle_downloads_status_check CHECK ((status IN ('queued', 'ready', 'failed'))),
    CONSTRAINT subtitle_downloads_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    CONSTRAINT subtitle_downloads_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE SET NULL,
    CONSTRAINT subtitle_downloads_subtitle_id_fkey FOREIGN KEY (subtitle_id) REFERENCES subtitles(id) ON DELETE SET NULL
);

CREATE INDEX subtitle_downloads_created ON subtitle_downloads (created_at);

CREATE INDEX subtitle_downloads_file ON subtitle_downloads (media_file_id, provider, candidate_id);
