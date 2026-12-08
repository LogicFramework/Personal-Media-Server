-- SQLite baseline of the Activity module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE playback_progress (
    profile_id INTEGER NOT NULL,
    title_id INTEGER NOT NULL,
    media_file_id INTEGER,
    position_ms INTEGER NOT NULL,
    duration_ms INTEGER,
    state TEXT NOT NULL,
    play_count INTEGER NOT NULL DEFAULT 0,
    last_played_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (profile_id, title_id),
    CONSTRAINT playback_progress_duration_ms_check CHECK ((duration_ms > 0)),
    CONSTRAINT playback_progress_play_count_check CHECK ((play_count >= 0)),
    CONSTRAINT playback_progress_position_ms_check CHECK ((position_ms >= 0)),
    CONSTRAINT playback_progress_state_check CHECK ((state IN ('partial', 'watched'))),
    CONSTRAINT playback_progress_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE SET NULL,
    CONSTRAINT playback_progress_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
    CONSTRAINT playback_progress_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX playback_progress_file ON playback_progress (media_file_id);

CREATE INDEX playback_progress_recent ON playback_progress (profile_id, last_played_at DESC);

CREATE INDEX playback_progress_title ON playback_progress (title_id);

CREATE TABLE watch_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    profile_id INTEGER NOT NULL,
    title_id INTEGER NOT NULL,
    started_at TEXT NOT NULL,
    ended_at TEXT NOT NULL,
    completed INTEGER NOT NULL DEFAULT 0 CHECK (completed IN (0, 1)),
    target TEXT NOT NULL,
    CONSTRAINT watch_history_target_check CHECK ((target IN ('browser', 'cast'))),
    CONSTRAINT watch_history_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
    CONSTRAINT watch_history_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX watch_history_recent ON watch_history (profile_id, ended_at DESC, id DESC);

CREATE INDEX watch_history_title ON watch_history (title_id);

CREATE INDEX watch_history_viewing ON watch_history (profile_id, title_id, ended_at DESC);

CREATE TABLE favorites (
    profile_id INTEGER NOT NULL,
    title_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (profile_id, title_id),
    CONSTRAINT favorites_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
    CONSTRAINT favorites_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX favorites_title ON favorites (title_id);

CREATE TABLE watchlist_items (
    profile_id INTEGER NOT NULL,
    title_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (profile_id, title_id),
    CONSTRAINT watchlist_items_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
    CONSTRAINT watchlist_items_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX watchlist_items_title ON watchlist_items (title_id);
