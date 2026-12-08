-- SQLite baseline of the Metadata module (ADR-18, T10.2).
-- Final state of all PostgreSQL migrations of the module; generated, then reviewed by hand.

CREATE TABLE genres (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tmdb_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    fetched_at TEXT NOT NULL,
    CONSTRAINT genres_tmdb_id_key UNIQUE (tmdb_id)
);

CREATE TABLE title_genres (
    title_id INTEGER NOT NULL,
    genre_id INTEGER NOT NULL,
    PRIMARY KEY (title_id, genre_id),
    CONSTRAINT title_genres_genre_id_fkey FOREIGN KEY (genre_id) REFERENCES genres(id) ON DELETE CASCADE,
    CONSTRAINT title_genres_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX title_genres_genre ON title_genres (genre_id);

CREATE TABLE people (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    tmdb_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    fetched_at TEXT NOT NULL,
    CONSTRAINT people_tmdb_id_key UNIQUE (tmdb_id)
);

CREATE TABLE credits (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title_id INTEGER NOT NULL,
    person_id INTEGER NOT NULL,
    role TEXT NOT NULL,
    character_name TEXT,
    position INTEGER NOT NULL,
    CONSTRAINT credits_role_check CHECK ((role IN ('actor', 'director', 'writer'))),
    CONSTRAINT credits_person_id_fkey FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE,
    CONSTRAINT credits_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE
);

CREATE INDEX credits_person ON credits (person_id);

CREATE INDEX credits_title ON credits (title_id);

CREATE TABLE images (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title_id INTEGER,
    kind TEXT NOT NULL,
    source TEXT NOT NULL DEFAULT 'tmdb',
    remote_path TEXT,
    local_name TEXT,
    width INTEGER,
    height INTEGER,
    attempted_at TEXT,
    fetched_at TEXT,
    collection_id INTEGER,
    CONSTRAINT images_collection_kind CHECK (((collection_id IS NULL) OR (kind IN ('poster', 'backdrop')))),
    CONSTRAINT images_kind_check CHECK ((kind IN ('poster', 'backdrop', 'still', 'portrait'))),
    CONSTRAINT images_owner CHECK (((title_id IS NULL) <> (collection_id IS NULL))),
    CONSTRAINT images_source_check CHECK ((source IN ('tmdb', 'manual'))),
    CONSTRAINT images_collection_id_fkey FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
    CONSTRAINT images_title_id_fkey FOREIGN KEY (title_id) REFERENCES titles(id) ON DELETE CASCADE,
    CONSTRAINT images_collection_unique UNIQUE (collection_id, kind),
    CONSTRAINT images_local_name_key UNIQUE (local_name),
    CONSTRAINT images_title_id_kind_key UNIQUE (title_id, kind)
);
