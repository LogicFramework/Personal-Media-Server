-- SQLite baseline of the Library module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE libraries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    kind TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    scan_interval_minutes INTEGER,
    last_scanned_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    owner_user_id INTEGER,
    shared_all INTEGER NOT NULL DEFAULT 0 CHECK (shared_all IN (0, 1)),
    CONSTRAINT libraries_kind_check CHECK ((kind IN ('movies', 'shows', 'mixed'))),
    CONSTRAINT libraries_name_check CHECK (((length(name) >= 1) AND (length(name) <= 100))),
    CONSTRAINT libraries_scan_interval_minutes_check CHECK ((scan_interval_minutes >= 5)),
    CONSTRAINT libraries_owner_user_id_fkey FOREIGN KEY (owner_user_id) REFERENCES users(id) ON DELETE RESTRICT
);

CREATE UNIQUE INDEX libraries_owner_name ON libraries (COALESCE(owner_user_id, 0), lower(name));

CREATE TABLE library_folders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    library_id INTEGER NOT NULL,
    root_key TEXT NOT NULL,
    relative_path TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT library_folders_library_id_fkey FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
    CONSTRAINT library_folders_root_key_relative_path_key UNIQUE (root_key, relative_path)
);

CREATE INDEX library_folders_library ON library_folders (library_id);

CREATE TABLE media_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    library_folder_id INTEGER NOT NULL,
    relative_path TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    modified_at TEXT NOT NULL,
    fingerprint TEXT,
    container TEXT,
    duration_ms INTEGER,
    bitrate INTEGER,
    status TEXT NOT NULL DEFAULT 'present',
    missing_since TEXT,
    probed_at TEXT,
    parsed TEXT CHECK (json_valid(parsed)),
    match_status TEXT NOT NULL DEFAULT 'pending',
    match_confidence REAL,
    last_error TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT media_files_check CHECK (((status = 'missing') = (missing_since IS NOT NULL))),
    CONSTRAINT media_files_match_status_check CHECK ((match_status IN ('pending', 'matched', 'review', 'manual', 'ignored'))),
    CONSTRAINT media_files_status_check CHECK ((status IN ('present', 'missing', 'error'))),
    CONSTRAINT media_files_library_folder_id_fkey FOREIGN KEY (library_folder_id) REFERENCES library_folders(id) ON DELETE RESTRICT,
    CONSTRAINT media_files_library_folder_id_relative_path_key UNIQUE (library_folder_id, relative_path)
);

CREATE INDEX media_files_fingerprint ON media_files (fingerprint);

CREATE INDEX media_files_match_status ON media_files (match_status);

CREATE TABLE media_streams (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    media_file_id INTEGER NOT NULL,
    stream_index INTEGER NOT NULL,
    kind TEXT NOT NULL,
    codec TEXT NOT NULL,
    profile TEXT,
    level INTEGER,
    width INTEGER,
    height INTEGER,
    bit_depth INTEGER,
    frame_rate REAL,
    hdr_format TEXT,
    channels INTEGER,
    language TEXT,
    label TEXT,
    is_default INTEGER NOT NULL DEFAULT 0 CHECK (is_default IN (0, 1)),
    is_forced INTEGER NOT NULL DEFAULT 0 CHECK (is_forced IN (0, 1)),
    CONSTRAINT media_streams_hdr_format_check CHECK ((hdr_format IN ('hdr10', 'hlg', 'dolby_vision'))),
    CONSTRAINT media_streams_kind_check CHECK ((kind IN ('video', 'audio', 'subtitle'))),
    CONSTRAINT media_streams_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    CONSTRAINT media_streams_media_file_id_stream_index_key UNIQUE (media_file_id, stream_index)
);

CREATE TABLE subtitles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    media_file_id INTEGER NOT NULL,
    source TEXT NOT NULL,
    stream_index INTEGER,
    relative_path TEXT,
    format TEXT NOT NULL,
    is_text INTEGER CHECK (is_text IN (0, 1)),
    language TEXT,
    is_forced INTEGER NOT NULL DEFAULT 0 CHECK (is_forced IN (0, 1)),
    is_sdh INTEGER NOT NULL DEFAULT 0 CHECK (is_sdh IN (0, 1)),
    cache_status TEXT NOT NULL DEFAULT 'none',
    cache_name TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT subtitles_cache_status_check CHECK ((cache_status IN ('none', 'pending', 'ready', 'failed'))),
    CONSTRAINT subtitles_check CHECK ((((source = 'embedded') AND (stream_index IS NOT NULL) AND (relative_path IS NULL)) OR ((source IN ('external', 'downloaded')) AND (stream_index IS NULL) AND (relative_path IS NOT NULL)))),
    CONSTRAINT subtitles_source_check CHECK ((source IN ('embedded', 'external', 'downloaded'))),
    CONSTRAINT subtitles_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE
);

CREATE UNIQUE INDEX subtitles_downloaded ON subtitles (media_file_id, relative_path) WHERE (source = 'downloaded');

CREATE UNIQUE INDEX subtitles_path ON subtitles (media_file_id, relative_path) WHERE (source = 'external');

CREATE UNIQUE INDEX subtitles_stream ON subtitles (media_file_id, stream_index) WHERE (source = 'embedded');

CREATE TABLE scan_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    library_id INTEGER NOT NULL,
    kind TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'running',
    started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at TEXT,
    files_seen INTEGER NOT NULL DEFAULT 0,
    files_added INTEGER NOT NULL DEFAULT 0,
    files_changed INTEGER NOT NULL DEFAULT 0,
    files_moved INTEGER NOT NULL DEFAULT 0,
    files_missing INTEGER NOT NULL DEFAULT 0,
    errors INTEGER NOT NULL DEFAULT 0,
    message TEXT,
    CONSTRAINT scan_runs_kind_check CHECK ((kind IN ('full', 'incremental'))),
    CONSTRAINT scan_runs_status_check CHECK ((status IN ('running', 'completed', 'incomplete', 'failed', 'cancelled'))),
    CONSTRAINT scan_runs_library_id_fkey FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE
);

CREATE INDEX scan_runs_library ON scan_runs (library_id, started_at DESC);

CREATE TABLE library_shares (
    library_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (library_id, user_id),
    CONSTRAINT library_shares_library_id_fkey FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
    CONSTRAINT library_shares_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX library_shares_user ON library_shares (user_id);

CREATE TABLE account_folders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    root_key TEXT NOT NULL,
    relative_path TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT account_folders_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT account_folders_user_id_root_key_relative_path_key UNIQUE (user_id, root_key, relative_path)
);
