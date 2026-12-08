-- SQLite baseline of the Playback module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE playback_sessions (
    id TEXT NOT NULL,
    token_hash TEXT NOT NULL,
    media_root_key TEXT NOT NULL,
    relative_path TEXT NOT NULL,
    target TEXT NOT NULL,
    mode TEXT NOT NULL,
    created_at TEXT NOT NULL,
    last_seen_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    revoked_at TEXT,
    status TEXT NOT NULL DEFAULT 'created',
    generation INTEGER NOT NULL DEFAULT 1,
    start_offset_ms INTEGER NOT NULL DEFAULT 0,
    actual_offset_ms INTEGER,
    audio_stream_index INTEGER,
    process_id INTEGER,
    error TEXT,
    user_id INTEGER,
    profile_id INTEGER,
    media_file_id INTEGER,
    subtitle_id INTEGER,
    auth_mark TEXT,
    audio_channels INTEGER,
    PRIMARY KEY (id),
    CONSTRAINT playback_sessions_mode_check CHECK ((mode IN ('direct', 'remux', 'audio_transcode', 'video_transcode'))),
    CONSTRAINT playback_sessions_owner CHECK ((((user_id IS NOT NULL) + (profile_id IS NOT NULL) + (media_file_id IS NOT NULL) + (auth_mark IS NOT NULL)) IN (0, 4))),
    CONSTRAINT playback_sessions_status_check CHECK ((status IN ('created', 'active', 'complete', 'idle', 'failed', 'stopped'))),
    CONSTRAINT playback_sessions_target_check CHECK ((target IN ('browser', 'cast'))),
    CONSTRAINT playback_sessions_media_file_id_fkey FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    CONSTRAINT playback_sessions_profile_id_fkey FOREIGN KEY (profile_id) REFERENCES profiles(id) ON DELETE CASCADE,
    CONSTRAINT playback_sessions_subtitle_id_fkey FOREIGN KEY (subtitle_id) REFERENCES subtitles(id) ON DELETE SET NULL,
    CONSTRAINT playback_sessions_user_id_fkey FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT playback_sessions_token_hash_key UNIQUE (token_hash)
);

CREATE INDEX playback_sessions_file ON playback_sessions (media_file_id);

CREATE INDEX playback_sessions_profile ON playback_sessions (profile_id);

CREATE INDEX playback_sessions_user ON playback_sessions (user_id);
