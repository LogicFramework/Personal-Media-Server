-- SQLite baseline of the Catalog module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE titles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL,
    parent_id INTEGER,
    library_id INTEGER,
    match_key TEXT,
    name TEXT NOT NULL,
    sort_name TEXT NOT NULL,
    search_name TEXT NOT NULL,
    season_number INTEGER,
    episode_number INTEGER,
    year INTEGER,
    match_locked INTEGER NOT NULL DEFAULT 0 CHECK (match_locked IN (0, 1)),
    added_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    recognized_name TEXT NOT NULL DEFAULT '',
    original_name TEXT,
    release_date TEXT,
    runtime_ms INTEGER,
    overview TEXT,
    rating REAL,
    content_rating TEXT,
    tmdb_id INTEGER,
    locked_fields TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(locked_fields)),
    metadata_status TEXT NOT NULL DEFAULT 'pending',
    metadata_attempted_at TEXT,
    metadata_fetched_at TEXT,
    collection_id INTEGER,
    collection_checked INTEGER NOT NULL DEFAULT 0 CHECK (collection_checked IN (0, 1)),
    CONSTRAINT titles_check CHECK (
CASE kind
    WHEN 'season' THEN ((parent_id IS NOT NULL) AND (library_id IS NULL) AND (season_number IS NOT NULL) AND (episode_number IS NULL))
    WHEN 'episode' THEN ((parent_id IS NOT NULL) AND (library_id IS NULL) AND (season_number IS NOT NULL) AND (episode_number IS NOT NULL))
    ELSE ((parent_id IS NULL) AND (library_id IS NOT NULL) AND (season_number IS NULL) AND (episode_number IS NULL) AND (name <> ''))
END),
    CONSTRAINT titles_collection_movie CHECK (((collection_id IS NULL) OR (kind = 'movie'))),
    CONSTRAINT titles_episode_number_check CHECK ((episode_number >= 0)),
    CONSTRAINT titles_kind_check CHECK ((kind IN ('movie', 'show', 'season', 'episode'))),
    CONSTRAINT titles_metadata_status_check CHECK ((metadata_status IN ('pending', 'matched', 'review', 'none', 'failed'))),
    CONSTRAINT titles_runtime_ms_check CHECK ((runtime_ms > 0)),
    CONSTRAINT titles_season_number_check CHECK ((season_number >= 0)),
    CONSTRAINT titles_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE SET NULL,
    CONSTRAINT titles_library_id_fkey FOREIGN KEY (library_id) REFERENCES libraries(id) ON DELETE CASCADE,
    CONSTRAINT titles_parent_id_fkey FOREIGN KEY (parent_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX titles_added ON titles (kind, added_at);

CREATE INDEX titles_collection ON titles (collection_id) WHERE (collection_id IS NOT NULL);

CREATE UNIQUE INDEX titles_episode ON titles (parent_id, episode_number) WHERE (kind = 'episode');

CREATE UNIQUE INDEX titles_match ON titles (library_id, kind, match_key, COALESCE((year), 0)) WHERE (match_key IS NOT NULL);

CREATE INDEX titles_metadata ON titles (metadata_status) WHERE (kind IN ('movie', 'show'));

CREATE INDEX titles_parent ON titles (parent_id);

CREATE UNIQUE INDEX titles_season ON titles (parent_id, season_number) WHERE (kind = 'season');

CREATE INDEX titles_sort ON titles (kind, sort_name);

CREATE UNIQUE INDEX titles_tmdb ON titles (library_id, kind, tmdb_id) WHERE ((tmdb_id IS NOT NULL) AND (kind IN ('movie', 'show')));

CREATE TABLE title_files (
    title_id INTEGER NOT NULL,
    media_file_id INTEGER NOT NULL,
    part_number INTEGER NOT NULL DEFAULT 1,
    version_label TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (title_id, media_file_id),
    CONSTRAINT title_files_part_number_check CHECK ((part_number >= 1)),
    CONSTRAINT title_files_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    CONSTRAINT title_files_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX title_files_file ON title_files (media_file_id);

CREATE TABLE title_matches (
    title_id INTEGER NOT NULL,
    status TEXT NOT NULL,
    reason TEXT,
    confidence REAL,
    candidates TEXT NOT NULL DEFAULT '[]' CHECK (json_valid(candidates)),
    fetched_at TEXT NOT NULL,
    PRIMARY KEY (title_id),
    CONSTRAINT title_matches_confidence_check CHECK (((confidence >= (0)) AND (confidence <= (1)))),
    CONSTRAINT title_matches_status_check CHECK ((status IN ('matched', 'needs_review', 'no_candidates'))),
    CONSTRAINT title_matches_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE TABLE collections (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tmdb_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    sort_name TEXT NOT NULL,
    search_name TEXT NOT NULL,
    overview TEXT,
    fetched_at TEXT NOT NULL,
    details_fetched_at TEXT,
    details_attempted_at TEXT,
    CONSTRAINT collections_name_check CHECK ((name <> '')),
    CONSTRAINT collections_tmdb_id_key UNIQUE (tmdb_id)
);
