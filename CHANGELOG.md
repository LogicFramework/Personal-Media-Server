# Changelog

Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The project will use [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- 2026-12-05: aaPanel templates in `deploy/aapanel/` (Nginx includes, Supervisor programs for the worker and streamer, crontab) and `pms:doctor` reports an `open_basedir` of the command line PHP or of a site `.user.ini` that blocks the application, cache or a media root (T2.7). Nginx syntax checked against an imitated panel site; not tried on aaPanel.
- 2026-12-05: The library pages (list, new library, library, add folder, folder access) and the error pages use the graphite and amber design: library tiles, file counts, a two-column library page on wide screens and a folder picker with icons (T2.8).
- 2026-12-05: PHP 8.3 is supported besides 8.4: no 8.4-only functions, dependencies resolved for 8.3, tests on both versions in CI, and `PMS_PHP_VERSION` selects the development image.
- 2026-12-05: `Catalog` module (completes T3.6): movies, shows, seasons and episodes created from recognized names and linked to files, with multi-episode files, parts and versions; assumed or unrecognized names flagged for review; `catalog_link` and scheduled `schedule_catalog_links` jobs; plain Movies, TV Shows and title pages limited to the libraries an account may see, in English and Romanian. A moved or renamed file is now looked at again unless its match was set by a person. Database migration required; already scanned files are linked within 5 minutes.
- 2026-12-05: Quality checks (T2.2): PSR-12 with PHP_CodeSniffer, static analysis with PHPStan (level 5, existing findings baselined) and `composer audit` in a separate CI job; Composer scripts `cs`, `analyse`, `test` and `check`. New development dependencies: `phpstan/phpstan` and `squizlabs/php_codesniffer`. Green on GitHub for `main` (`a75c141`), which completes T2.2.
- 2026-12-05: Playback endpoints for scanned files (T6.2, PLY-08): `/api/v1/playback` (create, status, seek, stop) for a signed-in account with a selected profile, grants bound to account, profile and media file and checked again on every request (sharing, disabled library, taken-away folder, password, PIN, sign-out), stream limit, Cast device profiles, and WebVTT subtitles under `/stream/{token}/subtitles/` converted by the `convert_subtitle` job. Transcoded audio now keeps the client's channel limit. Database migration required.
- 2026-12-05: Libraries per account (T3.8, LIB-11 to LIB-13): library pages in the web interface, an owner for each library, folders an administrator gives to accounts, a folder picker, private libraries that can be shared for viewing, scans and settings from the browser, English and Romanian. Database migration required.
- 2026-12-05: Health check `php spark pms:doctor` (part of T2.7), in a new `Admin` module: PHP, database, binaries, GuessIt, writable directories, read-only media roots, TMDB (only with a token) and the worker, stream supervisor and scheduler. Read-only; exits non-zero on failure. Passes in Docker; not yet run on a server.
- 2026-12-05: Interface design (T2.8): graphite theme with an amber accent, own icon sprite, top and bottom navigation, restyled account pages, interface language per profile (English and Romanian), and a design preview with sample data under `/preview` (home, movies with *Surprise me*, title page, casting remote), switched by `pms.uiPreview`.
- 2026-12-05: `worker` and `scheduler` services in the Compose development stack (T2.6), and the native aaPanel Supervisor and cron equivalent in DEPLOYMENT (not yet validated on a server). Removed the outdated test database override instructions there.
- 2026-12-05: Library scanning (T3.1 to T3.3, T3.5, T3.7, file level of T3.4): library tables, folders validated against the media roots, incremental `scan_library` job with scheduled and manual scans, safety guards for unavailable or emptied folders, FFprobe, GuessIt and subtitle results stored, move detection by fingerprint, `library_files_changed` event and `library:*` spark commands. `NativeProcessRunner` no longer fails when a signal interrupts its wait.
- 2026-12-05: Stream supervisor hardening (T6.3, PLY-09): single-instance lock, FFmpeg tied to the supervisor's life with `setpriv`, orphan search of the process table at start, stop-before-database shutdown, cache hard limit and eviction, stall detection, and kill and restart tests with real processes.
- 2026-12-05: WebVTT cue shifting for seek restarts (`poc:subtitle --offset`) and local synchronization results with browser playback (part of T1.6).
- 2026-12-05: Security headers (T2.5, NFR-07): Content Security Policy on every response (this origin only, no inline scripts or styles), HSTS over TLS, stand-alone error pages with a linked stylesheet and noindex, and tests. Nginx must be reloaded.
- 2026-12-05: Backup and restore (T8.2, built ahead): `deploy/backup/pms-backup.sh` for the database, `writable/uploads` and configuration, with checksums, retention, refusal to write under a media root and transactional restore; Compose services in `deploy/backup/compose.backup.yaml`. Restore rehearsed in Docker; aaPanel not yet.
- 2026-12-04: Integrated the parallel work (T1.3, T1.6, T2.1, T2.3, T2.4, T2.6, T3.5 to T3.7 parts, T4.1 parts, T6.1, T6.5 parts): modules are registered automatically from `modules/`, and CI installs FFmpeg and GuessIt.
- 2026-12-04: HLS remux and audio-only transcode proof of concept (T1.5): stream supervisor (`spark stream:supervise`) and `streamer` service, HLS endpoints, keyframe-aligned seek restart, `poc:seek`, real FFmpeg tests.
- 2026-12-04: Vendored hls.js 1.7.4 (Apache-2.0); seeking in a still-growing HLS playlist verified locally (T1.5).
- 2026-12-04: Public repository files: MIT License (resolves Q-13), contributing guide, code of conduct, security policy, issue and pull request templates, Dependabot and a basic CI workflow (not yet run on GitHub).
- 2026-12-04: External Media Sources design and the proposed defaults for Q-15 to Q-20 approved. Implementation remains unscheduled until Phase 9.
- 2026-12-04: Design (not implementation) of the optional External Media Sources module: requirements EXT-01 to EXT-13, questions Q-15 to Q-20, architecture, database, API, security, UI, deployment, roadmap Phase 9 and tasks.
- 2026-12-04: Authorized Direct Play proof of concept (T1.4): playback grants, `/stream/{token}/file` delivered by Nginx, `poc:grant` and `poc:revoke`, token redaction in logs, tests on PostgreSQL.
- 2026-12-04: Playback decision engine with Cast reference profiles (T6.1, built ahead of the phase order); reason and error codes listed in API, decision rules in STREAMING.
- 2026-12-04: Watch state rules for progress, aggregation, manual marking, next episode and continue watching (database-free part of T6.5).
- 2026-12-04: `Metadata` module (T4.1, database-free part of T4.2): TMDB v3 client behind `MetadataProvider` with timeouts, bounded retries and typed failures; match scorer that leaves doubtful matches for review. Tested with faked responses only; nothing is stored yet.
- 2026-12-04: `Library` module, parts without a database (T3.5 to T3.7): process runner for CLI workers, FFprobe prober, GuessIt batch script and filename recognition with a corpus of 114 invented names, external subtitle discovery. The development image now sets `pms_pythonPath`.
- 2026-12-04: Job queue (T2.6, ADR-02): `Jobs` module with a PostgreSQL queue (`FOR UPDATE SKIP LOCKED`), named queues, `jobs:work` and `jobs:schedule`, retry with back-off, de-duplication, heartbeat and stale-job recovery, cancellation, progress, pruning and shutdown on signals. Built ahead of the Phase 1 review.
- 2026-12-04: Identity module (T2.1, T2.3, T2.4), built ahead of the Phase 1 review: modules auto-registered from `modules/`, base layout with vendored Bootstrap 5.3.9 and language files, CodeIgniter Shield 1.5.0 accounts with roles `admin` and `member`, `pms:user:create`, deny-by-default authentication, sign-in throttling, session timeouts, CSRF, profiles with built-in avatars and hashed PINs with lockout, database sessions and the `audit_events` table.
- 2026-12-04: Synthetic playback test media generator (`tools/make_test_media.py`) and sample list with FFprobe results (`docs/TEST-MEDIA.md`), part of T1.3.
- 2026-12-04: Proof of concept environment (T1.1): CodeIgniter 4.7.6 skeleton, Docker Compose stack (PHP 8.4, PostgreSQL 18, Nginx), shared Nginx includes, read-only media mount, `/ping` and smoke tests.
- 2026-12-04: Project foundation documentation: requirements, architecture, database, API, streaming, UI/UX, security, deployment, roadmap, tasks, README and development instructions.
- 2026-12-04: Initial dependency and license review. Architecture is proposed and not yet approved.
- 2026-12-04: Subtitle conversion proof of concept (part of T1.6): external SRT, VTT, ASS/SSA and embedded text subtitles to UTF-8 WebVTT in the cache, legacy encoding handling, `poc:subtitle`, tests and extraction timings. Needs the PHP `iconv` extension.

### Fixed

- 2026-12-05: A media root that `open_basedir` forbids made the folder picker answer with a generic error 500, reproduced in tests and locally. The library pages now say whether a root is forbidden to PHP, missing or unreadable, an unreadable folder is no longer shown as empty, and a server without media roots says so. Playback requests no longer fail with a 500 for such a root either.
- 2026-12-05: Interface after a 360 px, keyboard and light theme check (T2.8): visible focus on buttons and fields, stronger form control borders and checkbox marks, larger links on the profile pages, focus kept clear of the bottom bar, and a title on the refusal page.
- 2026-12-05: Retrying a job whose de-duplication key was taken at the same moment threw a database error instead of refusing the retry.
- 2026-12-05: A seek restart of a Matroska file with B-frames began one keyframe before the recorded offset, which would have shifted subtitles and positions; transcoded audio also started late in restarted runs.

### Changed

- 2026-12-05: Owner's design decision: the interface is streaming-style, with a featured title and short rows, instead of excluding them (UI-UX); Q-10 changed to English and Romanian; added BRW-07.
- 2026-12-05: AI assistant instruction files are no longer tracked in the repository; the project rules and conventions are in the contributing guide.
- 2026-12-04: Architecture, roadmap and the proposed defaults for Q-01 to Q-14 approved as the basis for the Phase 1 proof of concept.
