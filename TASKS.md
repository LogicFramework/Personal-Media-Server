# Tasks

Each task is done when its acceptance criteria (**AC**) are met, tests pass and affected documents are updated. Requirement IDs refer to [REQUIREMENTS](docs/REQUIREMENTS.md).

## Phase 0 — Foundation

- [x] **T0.1** Write project documentation. **AC:** all requested documents exist and cross-reference each other.
- [x] **T0.2** Review architecture and roadmap. **AC:** ADRs accepted or changed; decision recorded in CHANGELOG.
- [x] **T0.3** Answer Q-01 to Q-14. **AC:** each has an answer or an accepted default in REQUIREMENTS.
- [x] **T0.4** First commit and branch naming (`main`). **AC:** `.gitignore` excludes `.env`, `vendor/`, `writable/` contents, caches and media; no secrets committed.

## Phase 1 — Proof of concept (disposable code, on a `poc/` branch)

- [x] **T1.1** Minimal environment: CI4 skeleton, Compose stack, Nginx include. **AC:** `docker compose up` serves a page; media mounted read-only.
- [ ] **T1.2** TLS and LAN hostname usable by the Google TV. **AC:** the device loads a test MP4 from PMS over HTTPS.
- [ ] **T1.3** Test media set (MP4/MKV, H.264/HEVC, AAC/AC-3/DTS, multiple audio, SRT/ASS/embedded/PGS, one 4K HDR). **AC:** list with FFprobe output recorded; samples not committed.
  Synthetic set done ([TEST-MEDIA](docs/TEST-MEDIA.md)); real household files still needed.
- [ ] **T1.4** Grant tokens with `X-Accel-Redirect` (P1). **AC:** P1 passes; automated tests for expiry, revocation and wrong file; no token in Nginx error or PHP logs.
  *Status 2026-12-04:* implemented; tests and local checks pass. Open: run P1 on the target server (with T1.10).
- [ ] **T1.5** HLS remux and stream supervisor spike (P2, P3). **AC:** P2 and P3 pass or a fallback is chosen with measurements.
  *Status 2026-12-04:* implemented; tests and local measurements done. Seeking in a growing playlist works with the vendored hls.js. Open: run P2 and P3 on the target server.
- [ ] **T1.6** Subtitle conversion and sync (P4). **AC:** P4 results recorded.
  *Status 2026-12-05:* conversion implemented, extraction time recorded; synchronization after seek and browser playback checked locally with generated media (cues within about 0.1 s). Open: run on the target server with real files.
- [ ] **T1.7** Cast with Default Media Receiver (P5, P6). **AC:** results per device and codec recorded.
- [ ] **T1.8** Custom receiver progress (P7). **AC:** ADR-08 decided.
- [ ] **T1.9** Measurements and transcode benchmark (P8, P9). **AC:** numbers recorded in STREAMING.
- [ ] **T1.10** aaPanel smoke test of T1.4–T1.5. **AC:** works on the target server; deviations added to DEPLOYMENT.
- [ ] **T1.11** Go/no-go review. **AC:** documents and ADRs updated.

## Phase 2 — Core platform

T2.1, T2.3 and T2.4 were built ahead of the Phase 1 review at the owner's request (2026-12-04), because they do not depend on its outcome.

- [x] **T2.1** Project skeleton with modules, language files and base layout. **AC:** modules auto-discovered; no hard-coded UI strings.
- [x] **T2.2** CI: tests on PostgreSQL, static analysis, coding standard, `composer audit`. **AC:** pipeline green on a clean checkout.
  PSR-12 check, PHPStan (level 5, baseline) and `composer audit`. Green on GitHub for `main` at `a75c141` (checked 2026-12-05): the quality job and the tests on PHP 8.3 and 8.4.
- [x] **T2.3** Shield accounts, roles, CLI admin creation (ACC-01/02). **AC:** all routes deny anonymous access by default; login throttled; tests.
- [x] **T2.4** Profiles, avatars, PIN (PRO-01/02). **AC:** hashed PIN; lockout; isolation tests. *Superseded by T14.1: one identity per account, no PIN.*
- [x] **T2.5** Security headers, CSP, noindex (NFR-07). **AC:** asserted by tests.
  Real Nginx responses are checked only where a web server is reachable (the Compose stack), not in CI. HSTS and the policy still need a look on the target server (with T1.10).
- [x] **T2.6** Job queue, worker, scheduler (ADR-02). **AC:** retry, de-duplication, stale recovery and cancellation tested.
  Compose runs it as the `worker` and `scheduler` services; the native Supervisor and cron setup is described in DEPLOYMENT (templates and a server check: T2.7).
- [ ] **T2.7** `pms:doctor` and aaPanel templates. **AC:** passes in Docker and on the server.
  *Status 2026-12-05:* `pms:doctor` built and tested, now also reporting an `open_basedir` that blocks the application, cache or media; in Docker with all services running no check fails (warnings: `zend.exception_ignore_args`, `pg_trgm` and `unaccent` not created; TMDB skipped without a token). aaPanel templates in `deploy/aapanel/`, their Nginx syntax checked against an imitated panel site; nothing proven on a panel. Open: run doctor and the templates on the server, a run with a real TMDB token.
- [ ] **T2.8** Interface design ([UI-UX](docs/UI-UX.md)): theme, icons, navigation, restyled account pages, English and Romanian, and components shown with sample data under `/preview`. **AC:** every UI string exists in both languages; preview off by default and behind sign-in; usable at 360 px and by keyboard.
  *Status 2026-12-05:* built; tests pass. In an emulated 360 px browser: sign-in, profiles, PIN, home, movies, shows, title, search, My List, library, folder access, refusal, 404 and preview pages (with the casting remote) show no horizontal overflow, in English and in places Romanian. Keyboard pass and light theme review done on the main flows; fixed: invisible or faint focus on buttons and fields, hard to see control borders and checkbox marks, small links on the profile pages, untitled refusal page. Pages added after this check need their own. Open: check on a real phone.

## Phase 3 — Library

- [x] **T3.1** Libraries and folders with media root validation (LIB-01/02). **AC:** traversal and symlink escape rejected.
  Managed with `library:*` spark commands and the library pages (T3.8); administrators reach them from the admin pages (T8.1). The JSON admin API is not built.
- [x] **T3.2** Recursive and incremental scanner (LIB-03/04/09). **AC:** unchanged second scan reprocesses nothing.
- [x] **T3.3** Safety guards (LIB-05/06/10). **AC:** unmounted-folder test keeps all data; a test proves no write operations reach media.
- [x] **T3.4** Move detection (LIB-07). **AC:** renamed file keeps progress.
  Moved files keep their `media_files` id within a library; progress and history stay with a renamed title, or follow the file to the titles that take over (renumbered episode, renamed show folder), tested with real scans. Not covered: moves between libraries and renames onto paths other files just had.
- [x] **T3.5** FFprobe integration (LIB-08). **AC:** streams stored; corrupt file recorded as error without stopping the scan.
- [x] **T3.6** GuessIt batch parsing and title mapping (REC-01/02/03). **AC:** fixture corpus of at least 100 file names, including multi-episode and specials, passes.
  `tools/guessit_batch.py`, `FilenameParser`, mapping to movie / season / episode, corpus of 114 names; `parsed` is stored by the scan (T3.2). The `Catalog` module creates and links movies, shows, seasons, episodes and `title_files` (multi-episode files, parts, versions) and flags assumed or unrecognized names for review.
- [x] **T3.7** Subtitle discovery. **AC:** language, forced and SDH detected from names.
  External files and embedded streams are stored as `subtitles` rows during a scan.
- [x] **T3.8** Libraries per account, managed in the web interface (LIB-11/12/13). **AC:** another account cannot see or change a private library; an account cannot reach folders it was not given, also through links.

## Phase 4 — Metadata and correction

- [x] **T4.1** TMDB client with rate-limit handling (MET-01/06). **AC:** faked in tests; outage leaves catalog usable.
  Client and `fetch_metadata` job (`modules/Metadata`); outage, rate limit and rejected token tested against a scanned catalog. Not yet run with a real token **(validate)**.
- [x] **T4.2** Matching with confidence and review queue (REC-05). **AC:** low confidence never auto-applied.
  Matches and candidates stored; queue listed with `metadata:review`. Choosing a candidate and the web screen: T4.5. Thresholds untuned **(validate)**.
- [x] **T4.3** Local artwork and attribution (MET-02/03). **AC:** no browser request to TMDB; notice and logo on About.
  *Status 2026-12-05:* artwork downloaded and served locally (delivery checked through Nginx in Docker); pages reference no TMDB address; About shows the notice. *2026-12-07:* the unmodified official logo ("Primary short (blue)", SVG, 2232 bytes) from themoviedb.org/about/logos-attribution is `public/assets/vendor/tmdb/tmdb-logo.svg`; About shows it.
- [x] **T4.4** Refresh and expiry (MET-04). **AC:** time-travel test: nothing from TMDB older than six months remains.
  Refresh after 150 days, deletion after 175, run by `schedule_metadata`; tested by ageing the stored times with TMDB reachable and not. Backups are outside the job's reach.
- [x] **T4.5** Manual correction UI (REC-06/07). **AC:** corrections survive rescan and refresh. *Note 2026-12-07:* the Titles tab also has a name search (any movie or show, any library) with a *Correct* button per entry, so a wrong match outside the queue can be reached.
  Pages `/admin/review` and `/admin/files`; tested against real scans with a pretend TMDB. Not built: applying a correction to a whole folder at once.

## Phase 5 — Browsing

- [x] **T5.1** Lists and grid, sort, filters, pagination (BRW-03/04/06). **AC:** NFR-04 met with 20,000 seeded files.
  `/movies` and `/shows` with every sort and the library, genre, year and watch state filters, grid and list view, numbered pages, and a home page with *Continue and next up* and *Recently added*. Under 300 ms with 20,000 seeded files in Docker on a development PC ([measurements](docs/DEPLOYMENT.md#browsing-speed-nfr-04)); not measured on the target server. Filters by resolution and language (BRW-05) added 2026-12-10. Not built: the JSON catalog API.
- [x] **T5.2** Search (BRW-01/02). **AC:** typo and accent tests.
  Names, original names, episode names and actors, forgiving accents and typos, tested on PostgreSQL. The similarity threshold is untuned against a real library.
- [x] **T5.3** Detail pages for movies, shows, seasons. **AC:** usable at 360 px and by keyboard.
  Movie and show pages, with seasons on the show page, Play and Resume links to the player, and watched, favorite and watchlist buttons. Checked on seeded sample data, without artwork or media files, in the built-in Chromium only: no horizontal overflow at 360 px; focus visible; play, mark and season controls reachable and working from the keyboard. A mark button reloads the page at the marked place without restoring focus to the button. Not checked on a phone, in other browsers or with a screen reader (T8.3).
- [x] **T5.4** Favorites, watchlist, manual watched state (ACT-02/03/06). **AC:** isolated per profile.
  Buttons on the title pages, My List with watchlist, favorites and history, and the API endpoints; isolation and library access tested. Lists follow titles whose files move (`TitlesReplaced`).
- [x] **T5.5** *Surprise me* (BRW-07) on real data. **AC:** only unwatched titles of the current filter; per profile.
  Offers only titles with a present file in an enabled library.
- [x] **T5.6** Collections (BRW-08). **AC:** a collection lists only the movies a visible library holds; a corrected record moves the movie to its own collection; nothing of a collection outlives MET-04.
  *Collections* in the navigation, a list with name filter, a collection page with *Play next* and the movies in release order, a link from each movie page, and search by name. TMDB's `belongs_to_collection` and `GET /collection/{id}` are read, pictures are local; movies matched earlier are asked once more. Each part also stays in Movies. Tested against a pretend TMDB and on PostgreSQL; the field names of the answers are **(validate)**d only against TMDB's documentation and one run on the development library.

## Phase 6 — Playback (MVP)

- [x] **T6.1** Playback decision engine (PLY-02/03/04). **AC:** table-driven tests for every mode and reason.
- [x] **T6.2** Grants and streaming endpoints (PLY-08). **AC:** SECURITY required tests pass.
  `/api/v1/playback` and `/stream/` for scanned files, with WebVTT delivery. Left to later tasks: progress reporting and next episode (T6.5), playing by title (T3.6), profile language preferences and the player (T6.4). Administrators list and stop streams on the admin Streams page (T8.1).
- [x] **T6.3** Stream supervisor, limits, cleanup (PLY-09). **AC:** no orphan processes after kill and restart tests.
  Kill and restart tests with real processes pass in Docker. Natively under aaPanel: T1.10.
- [ ] **T6.4** Web player, audio and subtitle menus (PLY-01/05/06). **AC:** manual matrix on Chrome, Edge, Firefox, Android and Safari recorded.
  *Status 2026-12-05:* player built, reached from the library pages; tests pass; checked only in the built-in Chromium ([results and what is untested](docs/STREAMING.md#web-player-t64)). Title pages link to it (T5.3). Open: the matrix on Chrome, Edge, Firefox, Android and Safari; remuxed AAC with a custom channel layout fails in Chromium; profile audio and subtitle language preferences (PRO-03). Watch data was connected on 2026-12-06 (T6.5).
- [x] **T6.5** Progress, history, continue watching, next episode (ACT-01/04/05). **AC:** threshold and ordering rules tested.
  *Status 2026-12-05:* server side done and tested on PostgreSQL: storage, progress reports through playback grants, continue-watching, history, state, watched and next-episode endpoints, configurable thresholds, per-profile isolation.
  *Status 2026-12-06:* player connected: resumes, reports (the last report ends the session), offers the next part or episode with optional autoplay; threshold, ordering, resume and per-profile isolation tests pass, as do Node tests of the reporting and offer logic. Resume, reporting, leaving and the next offer checked only in the built-in Chromium ([results](docs/STREAMING.md#web-player-t64)).
- [x] **T6.6** Subtitles from the internet (PLY-10, PRO-03 in part). **AC:** research recorded (ADR-17); the profile has a subtitle language; search by title, year, season and episode through a queued job; a chosen subtitle is stored outside the media roots, converted and selectable in the open player; limits, address and authorization tests pass.
  *Status 2026-12-07:* built and tested against a fake provider and SubDL fixtures; the real job path was run against `api.subdl.com` once with an invalid key (answered and handled as "key refused"). **Not verified with a valid SubDL key**: field names and error wording in live answers, a real download. The audio language preference and the subtitle mode of PRO-03 remain open.

## Phase 7 — Google Cast

- [ ] **T7.1** Sender integration and remote view (CST-01). **AC:** controls work from desktop and Android.
  *Status 2026-12-10:* sender and remote view built, off by default, tested against a fake Cast framework only; not tried on any device.
- [ ] **T7.2** Tracks while casting (CST-02). **AC:** audio and subtitle switching on the household device.
  *Status 2026-12-10:* audio switching (new session) and subtitle switching built; not verified on a device.
- [ ] **T7.3** Progress and receiver (CST-03/04). **AC:** position within 15 s after sender is closed (if CST-04 kept).
  *Status 2026-12-10:* the sender reports progress while connected (CST-03); the custom receiver (CST-04) is not built.

## Phase 8 — Hardening and 1.0

- [ ] **T8.1** Admin pages: jobs, streams, users, settings, health (ADM-01 to ADM-05).
  **AC:** every action authorized and audited.
  *Status 2026-12-05:* pages under `/admin` built for accounts and their profiles, streams, jobs and scans, playback settings and health; authorization, password and audit tests pass. Reviewing and correcting matches (ADM-02) came with T4.5 and is the *Review queue* section of these pages. Open: the JSON admin API, check on the target server.
- [ ] **T8.2** Backup and restore procedure. **AC:** restore rehearsed.
  *Status 2026-12-05:* built ahead (`deploy/backup/`, [DEPLOYMENT](docs/DEPLOYMENT.md#backups)); restore rehearsed in Docker, script safety tests pass. Open: backup and restore on the aaPanel server.
- [ ] **T8.3** Accessibility, RTL and i18n check. **AC:** no hard-coded strings; keyboard pass.
  *Status 2026-12-07 (done without devices):* no user-facing text outside `lang()` in app and module views or in `public/assets/js` (only the framework's debug error pages, shown in development); English and Romanian files match key by key (13 files, 862 keys); `<html>` carries `lang` and `dir`, Bootstrap RTL is vendored. Open: the keyboard pass and a screen-reader and RTL look in real browsers.
- [ ] **T8.4** Security review and dependency/license audit. **AC:** no open high findings.
  *Status 2026-12-07:* `composer audit` reports no advisories; the license table matches the installed packages (Composer: MIT/BSD-3-Clause; GuessIt 4.5.5 LGPL-3.0-or-later with rebulk MIT, babelfish and python-dateutil BSD-3-Clause; vendored Bootstrap MIT and hls.js Apache-2.0 with their license files). The subtitle code was reviewed for SSRF (fixed hosts, no redirects, size limits), archive handling (no entry name used as a path, sizes and CRC checked) and key handling (never logged): no finding. Open: a review of the whole code base by a second reader, and the Python audit in CI.
- [x] **T8.6** Installation with Docker in one image (added 2026-12-08 at the owner's request; production moves to Docker). **AC:** one command starts everything; the database, secrets and migrations are set up by the first start; `pms:doctor` passes; data survives a restart.
  `compose.prod.yaml` and `docker/aio/`: PostgreSQL 18 (PGDG), PHP-FPM, Nginx, FFmpeg, GuessIt and worker, streamer and scheduler under Supervisor, with an external database as an option. Built on the user's machine, not published (FFmpeg). Checked on an empty media folder only; a real library, playback and GPU acceleration are **(validate)**. Still to do: a first-run setup page in the browser, `pms:doctor` fix hints, backup of this layout (`deploy/backup/`), HTTPS in the image.
- [ ] **T8.5** Release 1.0. **AC:** CHANGELOG and version tag.

## Phase 9 — External sources (removed)

The external sources module was built in Phase 9 and **removed on 2026-12-09 at the owner's decision** (code, tables, documents and requirements EXT-01 to EXT-13). It is in the git history if it is wanted again.

## Phase 10 — SQLite (decided 2026-12-08 by the owner; ADR-18)

PostgreSQL leaves the application. Work in this order; each task is its own pull request, and the full test suite must pass on the database it targets before the next one starts.

- [x] **T10.1** Connection to SQLite. **AC:** the application connects to one SQLite file with WAL, `busy_timeout`, foreign keys and `synchronous=NORMAL`; `pms_fold` and a `REGEXP` function exist on every connection; a statement with `RETURNING` is refused.
  `App\Database\Sqlite` (a custom CodeIgniter driver on top of the framework's SQLite3 one) and the group `Config\Database::$sqlite`; `Folding::fold` is the PHP twin of `pms_fold` (lower case, accents removed, Turkish and Nordic letters mapped). `tests/database/SqliteConnectionTest.php`. PostgreSQL is still the default connection and the test database until T10.6; the test base and CI move then, because the SQL does not run on SQLite yet. `RETURNING` cannot be used with PHP's SQLite3 extension (it runs the statement twice), which changes T10.3 and T10.5: the 18 files that use it read ids with `insertID()` or `SELECT` inside `BEGIN IMMEDIATE`.
- [x] **T10.2** Schema: the 27 migrations rewritten for SQLite (types, identity, JSON checks, timestamp convention). **AC:** migrate from empty and roll back; `docs/DATABASE.md` updated; no migration refers to PostgreSQL. *Done as one baseline file per module (`modules/*/Database/Sqlite/schema.sql`), chosen by the driver inside the existing migrations; the PostgreSQL code in them is deleted in T10.9, when PostgreSQL leaves, so the application keeps running on it until then. Search tables and indexes are T10.4.*
- [x] **T10.3** Job queue and locks. **AC:** claim with `BEGIN IMMEDIATE`, `SELECT`, then `UPDATE` (no `RETURNING`); no advisory lock left; a test with two workers claims each job once; the scanner and the worker run together without "database is locked" errors under load. *Done: `JobQueue`, `Scheduler` and `JobMonitor` run on both databases through `App\Database\Dialect` (clock, intervals, epoch) without `RETURNING`; `App\Database\Locks` replaces the five advisory locks; the Jobs tests pass on SQLite (`database_tests_DBDriver=App\Database\Sqlite`), four processes claim 200 jobs once each with heartbeats; the PostgreSQL-only lock tests are skipped there.*
- [x] **T10.4** Search and folding. **AC:** title, people, collection and subtitle search return what they returned before (same fixtures, same order where it was defined), with and without diacritics, and tolerate typos as before. *Done: `pms_fold` and a PHP port of pg_trgm's `word_similarity` (`App\Database\Sqlite\WordSimilarity`, checked against the manual's example and against PostgreSQL on the same names) are SQLite functions; `Dialect` gives the three repositories (titles, collections, people) one SQL for both databases. FTS5 was not needed: 20,000 titles with a typo search that matches nothing take 0.5 s, a library of 3,000 about 0.1 s; an FTS5 trigram prefilter is the next step if a library outgrows that. There is no subtitle text search to port (the subtitle tables only cache provider searches). The same fixtures run against SQLite in T10.6, when the rest of the SQL of these repositories is ported (T10.5).*
- [x] **T10.5** JSON columns and the remaining PostgreSQL SQL in repositories (`::` casts, `DISTINCT ON`, `array_agg`, `string_agg`, intervals, `date_trunc`, `extract(epoch ...)`, `ON CONFLICT` forms). **AC:** the module tests pass on SQLite and on PostgreSQL. *Done in three ways, so that the live server keeps running on PostgreSQL until T10.9: (1) the SQL that differed is written once for both databases through `Dialect` (epoch, year, `startOf`, `nowMinus`, `rowLock`), plain `IN ?` lists instead of arrays, subqueries instead of `DISTINCT ON`, `Flag::is` for booleans (SQLite gives 0/1, PostgreSQL 't'/'f') and bound as PHP booleans; (2) `RETURNING`: a single-row `INSERT ... RETURNING` is answered by the driver (insert, then select by rowid), and an `UPDATE`/`DELETE` that must answer goes through `App\Database\Writes` (select the rows, then change them, inside one immediate transaction), everything else reads after writing; (3) `App\Database\Sqlite\PgSyntax` translates the few PostgreSQL idioms that remain in the SQL (`::int`/`::jsonb`/`::boolean` casts, `make_interval`, `interval '3 days'`, `extract(epoch|year FROM ...)`, `make_date`, `GREATEST`/`LEAST`, `FOR UPDATE`, `public.`) at query time; it and the PostgreSQL branches are deleted in T10.9. The suites of Jobs, Library, Catalog, Browse, Metadata, Activity, Identity, Playback, Subtitles and `tests/database` pass on SQLite; Sources passes except five tests that fail the same way on PostgreSQL on a machine whose `.env` switches the module on. Left for T10.6/T10.9: the Admin health checks that read `pg_stat_activity` and the PostgreSQL extensions (`DatabaseCheck`, `ProcessesCheck`, `HealthReports::isWorkerConnected`; worker liveness has to come from a heartbeat, not a connection name), five Admin tests that depend on them, and the cross-module test base.*
- [x] **T10.6** Every test on SQLite. **AC:** the whole suite passes; `composer cs` and `composer analyse` clean; the Health checks and `pms:doctor` describe SQLite (file, size, WAL, free space). *Done: the whole suite (1,536 tests) passes on one SQLite file apart from five Sources tests that fail the same way on PostgreSQL when the developer's `.env` switches the module on; `compose.yaml` runs the tests on SQLite, CI on SQLite and PostgreSQL until T10.9. `DatabaseCheck` reports the SQLite file, WAL and free space; worker liveness comes from `WorkerPresence` (a touched file and running-job heartbeats), not from a connection name.*
- [x] **T10.7** Backup and restore for SQLite (`deploy/backup/`). **AC:** consistent copy with `VACUUM INTO` or the backup API while the application runs; checksums; restore rehearsed. *Done: `pms-backup.sh` backs up and restores SQLite (PHP's SQLite3 runs `VACUUM INTO`; PHP 8.4 has no backup API, and no `sqlite3` binary is needed), PostgreSQL stays supported until T10.9. Four new tests (a copy made while a second connection holds rows in the log, restore with and without `--replace`, a stray log file, a writer in the way, a damaged copy); the restore was rehearsed with the real migrated schema.*
- [x] **T10.8** One-time import of the live PostgreSQL database into SQLite. **AC:** every table copied with row counts compared, sessions and playback grants left out, run on a copy of the live data first. *Done: `php spark pms:import-postgres <new file>` (`App\Database\Import\PostgresImporter`) migrates a new SQLite file in its own process, reads PostgreSQL inside one read-only repeatable-read transaction (the live application keeps running; nothing is written to PostgreSQL), checks that both have the same migrations, tables and columns, converts booleans, `timestamptz` (to UTC), `inet`, `jsonb`, copies in order with foreign keys off, compares every table's row count and runs `foreign_key_check` and `integrity_check`. Any failure deletes the new file. Tested against a real PostgreSQL (`tests/database/PostgresImporterTest.php`: time zone, booleans, ids and references, an out-of-date schema) and run on the development database (1,114 titles, 5,484 streams, 3,397 subtitles: all rows equal). It is removed in T10.9 or after the live migration, with the rest of the PostgreSQL code. *Removed 2026-12-18 (the owner did not need the PostgreSQL data), with `Config\Database::$import`, its test, the `db` service of `compose.yaml`, the PostgreSQL service of CI and the `pgsql` extension of the development image.**
- [x] **T10.9** Docker image and aaPanel without PostgreSQL. **AC:** `docker/aio` has no PostgreSQL; the first start creates the file and runs the migrations; `compose.yaml` (development) and CI follow; `docs/DEPLOYMENT.md`, `CLAUDE.md` and the license table updated (SQLite is public domain). *Done: no PostgreSQL in the image, the repository code or the tests, except the one-time importer (`pms:import-postgres`, `Config\Database::$import`, `tests/database/PostgresImporterTest.php`, which needs a PostgreSQL server and is skipped without one). The migrations only install the module baselines (`SqliteBaseline`); `PgSyntax`, `Locks` and every PostgreSQL branch of `Dialect`, `Writes` and the repositories are gone; the image keeps the database in `/data/db/pms.db`; CI runs one SQLite leg plus a PostgreSQL service for the import test; `docs/DEPLOYMENT.md` has the section "Moving from PostgreSQL". The live server must run the import before it gets this release.*

## Phase 11 — Simpler installation and use (asked by the owner on 2026-12-09)

- [x] **T11.1** One-command install and update. **AC:** `install.sh` / `install.ps1` ask only for the media folder and print the address and setup code.
- [x] **T11.2** No file editing after the install. **AC:** library scanned on creation; TMDB token typed in the browser and kept encrypted.
- [x] **T11.3** Navigation and empty screens. **AC:** libraries reachable from the main navigation; an empty home offers the next step.
- [x] **T11.4** Automatic backup of the all-in-one image. **AC:** daily backup and a restore command.
- [x] **T11.5** Documentation matches the installation.

## Follow-ups

- [x] **T12.3** Missing episodes (ADM-06, asked on 2026-12-17). **AC:** the administrator sees, per show, the aired episodes without a file and the next one to air; TMDB is asked at most daily per show; nothing is written to a media root; members get 403. *Done: `expected_shows` and `expected_episodes` (migration `2026-12-20-000001`), `ExpectedEpisodesSync` after the metadata lookup in `fetch_metadata`, `ExpectedEpisodes::report`, page `/admin/episodes`; tests `ExpectedEpisodesSyncTest` and `MissingEpisodesTest`. TMDB gives the original air date, which can differ by a day or two where the file appears **(validate)**.*
- [x] **T12.4** Scan trigger for Sonarr and Radarr (ADM-08, asked on 2026-12-21). **AC:** an administrator makes and revokes one key (password again, audited, shown once, stored as a hash); `POST /api/v1/integrations/scan` accepts it in a header or as the Basic password, never in the query string, limits wrong keys per address, reads the Sonarr and Radarr webhooks and queues incremental scans; members get 403 on the page. *Done: `IntegrationKey`, `ScanTrigger`, `ScanTriggerController`, page `/admin/integrations`; tests `ScanTriggerTest`. The webhook field names were read in the Sonarr and Radarr source (`WebhookEpisodeFile`, `WebhookMovie`, `WebhookMovieFile`, branch `develop`) on 2026-12-21; not tried against a running Sonarr or Radarr **(validate)**.*
- [x] **T12.5** Notifications by ntfy and webhooks (ADM-09, asked on 2026-12-21). **AC:** an administrator adds, tests and removes up to 10 targets (password again, audited); only http and https without credentials; secrets encrypted; delivery only in the worker with retries; messages carry titles, not people. *Done: `NotificationTargets`, `NotificationSender`, `Announcements`, jobs `announce_notifications` and `deliver_notification`, events `Notifications::RECORDED` and `TitleRequests::ADDED`, table `notification_targets`; tests `NotificationTargetsTest` and `NotificationsTest`. ntfy's JSON format was read in its documentation; not tried against a real ntfy server, Home Assistant or Discord **(validate)**.*
- [x] **T12.6** Two-factor sign-in for administrators (ACC-03, asked on 2026-12-21). **AC:** TOTP per RFC 6238 (test vectors), window of one step, each code once; enrolment confirmed by a code and the password, 10 recovery codes stored as hashes and shown once; every sign-in path that ends in a session or token asks for the code when it is on and not when it is off (web password, web email code, API password and code, `auth/login`, revision 1 `POST /devices`, host recovery; native authorization and pairing through the signed-in browser); 5 wrong codes lock a challenge, limits per address and account; off by the account, another administrator (password) and `pms:2fa:disable`; audited without codes. *Done: `Totp`, `TwoFactor`, `TwoFactorController`, `AccessLogin::complete()`/`completeTwoFactor()`, `/login/two-factor`, `POST /api/v1/auth/two-factor`, `TwoFactorDisableCommand`; tests `TotpTest`, `TwoFactorTest`. Not tried with a real authenticator app on a phone **(validate)**; the Android app does not ask for the code yet.*
- [x] **T12.1** Installation and use follow-ups (asked on 2026-12-10). **AC:** `.env` reaches the container; own password, profile preferences and list filters; backups include subtitles; tests pass. *Done: see CHANGELOG. LAN HTTPS is not tried on a phone or TV.*
- [x] **T12.2** Optional video transcoding (PLY-03, PLY-07 burn-in). **AC:** off by default; real FFmpeg tests for software encoding. *Done; hardware encoding is unverified and the benchmark of T1.9 is still open.*

- [x] **T11.1** First-run setup in the browser (ACC-02, decided 2026-12-09). **AC:** `/setup` creates the first administrator only while no account exists and only with the setup code; the checklist shows media folders, library, worker, TMDB and health. *Done: `FirstSetup`, `pms:setup:code`, `/setup`, `/admin/setup`; tests in `FirstSetupTest` and `SetupChecklistTest`. The TMDB token is not typed into a page (it is a secret kept in `.env`). Not built: creating the library inside the wizard (the existing page does it).*
- [x] **T11.2** `pms:doctor --fix` (decided 2026-12-09). **AC:** creates missing writable and cache directories, never inside a media root, changes nothing else. *Done: `DirectoryFixer`, tests in `DirectoryFixerTest` and `DoctorCommandTest`. Deliberately not fixed: permissions and ownership, migrations, processes; the check results already name the command for those.*
- [x] **T11.3** HTTPS in the Docker image (decided 2026-12-09: built-in Let's Encrypt with Caddy, plain HTTP kept). **AC:** `PMS_TLS_DOMAIN` gives HTTPS with a certificate; without it nothing changes. *Done: `docker/aio/tls-config.sh`, `caddy.sh`, a `caddy` program in the supervisor, Nginx behind Caddy on the loopback with the real client address; `TlsConfigTest`; smoke-tested on the built image with a self-signed certificate (sign-in over HTTPS, Secure cookie, HSTS, client address in the log). Not rehearsed: real ACME issuance and renewal **(validate)**. A LAN-only host name needs your own certificate files (DNS-01 is not in the stock Caddy).*
- [x] **T11.5** Mixed libraries (decided 2026-12-09). **AC:** a library with movies and shows together is split into movies and shows without the owner choosing a kind per folder; the show name comes from the start of the file name. *Done: `LibraryKind::Mixed`, `GuessItResultMapper::looksLikeEpisode`, migration `AllowMixedLibraries`, `library:kind`; tests in `GuessItResultMapperTest`, `GuessItFilenameParserTest` (runs the real GuessIt), `LibraryManagementTest`. Not built: changing the kind from the web page (use `library:kind`). Known limit: a name with neither an episode number nor a season folder (for example "Show 73. Bölüm" with no `E73`) is read as a movie.*
- [x] **T11.4** Docker only (ADR-19, decided 2026-12-09). **AC:** no aaPanel template, test or documentation left. *Done; `deploy/nginx/` stays as the shared include. The earlier aaPanel tasks (T2.7 templates and others) are historical.*

## Phase 13 — API for native and TV clients (asked by the owner on 2026-12-10)

Design: [client API](docs/superpowers/specs/2026-12-10-client-api-design.md). The apps are not part of it.

- [x] **T13.1** Devices. **AC:** token per device with pairing, `view` and `full` scopes, `/pair` and device lists, CORS, `/api/v1/server`; tests pass. *Done: see CHANGELOG and [API](docs/API.md#devices-and-pairing). Not tried: a full round trip with a signed-in browser on the running stack, and any real app or television. Open: unknown API addresses and uncaught 500s carry no CORS headers.*
- [x] **T13.2** Viewing: catalog, home, search, collections, signed artwork addresses, `docs/openapi.yaml`. *Done: see CHANGELOG and [API](docs/API.md#catalog-api); PHP tests with device tokens, among them hidden libraries on every catalog and artwork route, and a test that compares the routes with `openapi.yaml`. On the running stack only refusals, the preflight and the redaction of picture addresses in the access log were checked. Not tried: delivery of a real picture through Nginx, the new endpoints with a real account on the stack, and any real app or television.*
- [x] **T13.3** Administration API: libraries, folder access, accounts, settings, jobs, streams, health, files and title matching as JSON, with the roles, confirmation and audit events of the pages. *Done: see CHANGELOG and [API](docs/API.md#administration-api-apiv1admin-admin); PHP tests with device tokens and browser sessions. Not tried: any real app or television, the new routes on a running stack with a real account, and a real TMDB, FFmpeg or Cast device behind them.*

## Phase 14 — Accounts, sharing and multiple servers (contract revision 2)

- [x] **T14.1** Invitation-only admission, email login codes, one identity per account, grants and member limits, per-instance SMTP and reCAPTCHA, app credentials with refresh, native browser sign-in (PKCE), host recovery, web server list. **AC:** `docs/mobile-contract-v2.md` and `docs/contracts/mobile-v2/` in step with the real responses (`ContractV2Test`); tests for admission, codes, sessions, grants, limits and the migration refusal; two isolated servers exercised end to end. *Done and verified: see [progress](docs/progress-contract-v2.md) for what ran and what did not (no real SMTP, reCAPTCHA keys, TV, Android app or playback of real media on the new stack).*
