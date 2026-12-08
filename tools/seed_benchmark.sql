-- PostgreSQL only: it seeded the 2026-12-06 benchmark, before SQLite replaced PostgreSQL (ADR-18).
-- It does not load into SQLite; docs/DEPLOYMENT.md says the benchmark has to be repeated.
-- Invented catalog and watch data to measure browsing (NFR-04): 20,000 files as
-- 8,000 movies and 400 shows of 30 episodes, with genres, people, and a heavily
-- used profile. Rows only; no media file exists. For a throwaway development
-- database, never a real one:
--
--   docker compose exec -u www-data php php spark migrate --all
--   docker compose exec -u www-data php php spark pms:user:create bench
--   docker compose exec -T db psql -U pms -d pms -v ON_ERROR_STOP=1 -v account=bench < tools/seed_benchmark.sql
--
-- It needs a database without libraries and an account with the given name.

BEGIN;

SELECT set_config('bench.account', :'account', true);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM libraries) THEN
        RAISE EXCEPTION 'The database has libraries already: seed an empty one only.';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM users WHERE username = current_setting('bench.account')) THEN
        RAISE EXCEPTION 'There is no account named %.', current_setting('bench.account');
    END IF;
END
$$;

CREATE TEMP TABLE bench_words (n int, word text) ON COMMIT DROP;
INSERT INTO bench_words
SELECT row_number() OVER () - 1, word
FROM unnest(string_to_array(
    'Amber Harbor Silent River Northern Crimson Orchard Winter Lantern Meadow Granite Hollow '
    'Echo Summit Violet Falcon Ember Willow Cobalt Mirage Atlas Breeze Cinder Drift Étoile '
    'Frost Grove Haven Isle Juniper Kestrel Lumen Marble Nimbus Ocean Pine Quartz Raven '
    'Saffron Tundra Umbra Vale Wren Zephyr Ștefan Inimă Pădure Munte Ceață Zori', ' ')) AS word;

-- A name of three words, different for neighbouring numbers.
CREATE FUNCTION pg_temp.title_name(i int) RETURNS text LANGUAGE sql AS $$
    SELECT (SELECT word FROM bench_words WHERE n = i % 50) || ' ' ||
           (SELECT word FROM bench_words WHERE n = (i / 50 + 7) % 50) || ' ' ||
           (SELECT word FROM bench_words WHERE n = (i / 2500 + i * 3 + 13) % 50)
$$;

INSERT INTO libraries (name, kind) VALUES ('Benchmark movies', 'movies'), ('Benchmark shows', 'shows');
UPDATE libraries SET owner_user_id = (SELECT id FROM users WHERE username = current_setting('bench.account'));
INSERT INTO library_folders (library_id, root_key, relative_path)
SELECT id, 'main', 'bench/' || kind FROM libraries;

-- Movies
INSERT INTO titles (kind, library_id, match_key, name, recognized_name, sort_name, search_name, year,
                    rating, runtime_ms, overview, metadata_status, added_at)
SELECT 'movie', l.id, 'm' || i, n.name || ' ' || i, n.name || ' ' || i, lower(n.name) || ' ' || i, lower(n.name) || ' ' || i,
       1960 + i % 66, (i % 90) / 10.0 + 1, 5400000 + (i % 60) * 60000, 'An invented film for measurements.', 'matched',
       now() - make_interval(mins => i)
FROM generate_series(1, 8000) AS i
CROSS JOIN LATERAL (SELECT pg_temp.title_name(i) AS name) AS n
JOIN libraries AS l ON l.kind = 'movies';

-- Shows, seasons, episodes
INSERT INTO titles (kind, library_id, match_key, name, recognized_name, sort_name, search_name, rating, metadata_status)
SELECT 'show', l.id, 's' || i, n.name || ' Stories ' || i, n.name || ' Stories ' || i,
       lower(n.name) || ' stories ' || i, lower(n.name) || ' stories ' || i, (i % 90) / 10.0 + 1, 'matched'
FROM generate_series(1, 400) AS i
CROSS JOIN LATERAL (SELECT pg_temp.title_name(i * 31) AS name) AS n
JOIN libraries AS l ON l.kind = 'shows';

INSERT INTO titles (kind, parent_id, name, recognized_name, sort_name, search_name, season_number)
SELECT 'season', t.id, '', '', '', '', s
FROM titles AS t CROSS JOIN generate_series(1, 3) AS s
WHERE t.kind = 'show';

INSERT INTO titles (kind, parent_id, name, recognized_name, sort_name, search_name, season_number, episode_number, added_at)
SELECT 'episode', t.id, n.name, n.name, lower(n.name), lower(n.name), t.season_number, e,
       now() - make_interval(mins => (t.id % 9000)::int)
FROM titles AS t
CROSS JOIN generate_series(1, 10) AS e
CROSS JOIN LATERAL (SELECT pg_temp.title_name((t.id * 11 + e)::int) AS name) AS n
WHERE t.kind = 'season';

-- One file each: 20,000.
INSERT INTO media_files (library_folder_id, relative_path, size_bytes, modified_at, container, duration_ms, probed_at, match_status)
SELECT f.id, t.id || '.mkv', 2000000000, now(), 'matroska,webm', 3600000, now(), 'matched'
FROM titles AS t
JOIN library_folders AS f ON f.relative_path = 'bench/' || CASE t.kind WHEN 'movie' THEN 'movies' ELSE 'shows' END
WHERE t.kind IN ('movie', 'episode');

INSERT INTO title_files (title_id, media_file_id)
SELECT split_part(relative_path, '.', 1)::bigint, id FROM media_files;

INSERT INTO media_streams (media_file_id, stream_index, kind, codec, width, height)
SELECT id, 0, 'video', 'h264', CASE id % 3 WHEN 0 THEN 3840 WHEN 1 THEN 1920 ELSE 1280 END,
       CASE id % 3 WHEN 0 THEN 2160 WHEN 1 THEN 1080 ELSE 720 END
FROM media_files;

INSERT INTO media_streams (media_file_id, stream_index, kind, codec, channels, language)
SELECT id, 1, 'audio', 'aac', 2, 'en' FROM media_files;

-- Metadata
INSERT INTO genres (tmdb_id, name, fetched_at) SELECT i, 'Genre ' || i, now() FROM generate_series(1, 20) AS i;

INSERT INTO title_genres (title_id, genre_id)
SELECT t.id, g.id FROM titles AS t JOIN genres AS g ON g.tmdb_id IN (1 + t.id % 20, 1 + (t.id / 7 + 3) % 20)
WHERE t.kind IN ('movie', 'show') ON CONFLICT DO NOTHING;

INSERT INTO people (tmdb_id, name, fetched_at)
SELECT i, (SELECT word FROM bench_words WHERE n = i % 50) || ' ' || (SELECT word FROM bench_words WHERE n = (i / 50) % 50) || 'escu ' || i, now()
FROM generate_series(1, 25000) AS i;

INSERT INTO credits (title_id, person_id, role, character_name, position)
SELECT t.id, p.id, CASE WHEN c = 0 THEN 'director' ELSE 'actor' END, 'Someone', c
FROM titles AS t CROSS JOIN generate_series(0, 8) AS c
JOIN people AS p ON p.tmdb_id = 1 + ((t.id * 13 + c * 997) % 25000)
WHERE t.kind IN ('movie', 'show');

-- A profile that has seen much: a quarter of everything, much of it part way.
INSERT INTO profiles (user_id, name, avatar)
SELECT id, 'Benchmark', 'fox' FROM users WHERE username = current_setting('bench.account');

INSERT INTO playback_progress (profile_id, title_id, media_file_id, position_ms, duration_ms, state, play_count, last_played_at)
SELECT p.id, tf.title_id, tf.media_file_id,
       CASE WHEN tf.title_id % 16 = 0 THEN 1200000 ELSE 0 END, 3600000,
       CASE WHEN tf.title_id % 16 = 0 THEN 'partial' ELSE 'watched' END, 1,
       now() - make_interval(mins => (tf.title_id % 100000)::int)
FROM title_files AS tf CROSS JOIN profiles AS p
WHERE p.name = 'Benchmark' AND tf.title_id % 4 = 0;

INSERT INTO watch_history (profile_id, title_id, started_at, ended_at, completed, target)
SELECT profile_id, title_id, last_played_at - interval '1 hour' * r, last_played_at - interval '1 hour' * r + interval '50 minutes',
       state = 'watched', 'browser'
FROM playback_progress CROSS JOIN generate_series(0, 3) AS r;

INSERT INTO favorites (profile_id, title_id, created_at)
SELECT p.id, t.id, now() - make_interval(mins => (t.id % 5000)::int) FROM titles AS t CROSS JOIN profiles AS p
WHERE p.name = 'Benchmark' AND t.kind IN ('movie', 'show') AND t.id % 10 = 0;

INSERT INTO watchlist_items (profile_id, title_id, created_at)
SELECT profile_id, title_id, created_at FROM favorites;

COMMIT;

ANALYZE;
