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
- [x] **T2.4** Profiles, avatars, PIN (PRO-01/02). **AC:** hashed PIN; lockout; isolation tests.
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
  `/movies` and `/shows` with every sort and the library, genre, year and watch state filters, grid and list view, numbered pages, and a home page with *Continue and next up* and *Recently added*. Under 300 ms with 20,000 seeded files in Docker on a development PC ([measurements](docs/DEPLOYMENT.md#browsing-speed-nfr-04)); not measured on the target server. Not built: filters by resolution and language (BRW-05), the JSON catalog API.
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
- [ ] **T7.2** Tracks while casting (CST-02). **AC:** audio and subtitle switching on the household device.
- [ ] **T7.3** Progress and receiver (CST-03/04). **AC:** position within 15 s after sender is closed (if CST-04 kept).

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

## Phase 9 — External sources (optional, started 2026-12-07 at the owner's request)

Started on the owner's explicit request of 2026-12-07; tasks run in order, and nothing here is enabled unless the operator switches the module on. Design: [EXTERNAL-SOURCES](docs/EXTERNAL-SOURCES.md).

- [x] **T9.1** Terms and legal validation (X6, Q-15 to Q-20). **AC:** answers and go/no-go recorded. Recorded in `docs/REQUIREMENTS.md` on 2026-12-07 (safest defaults). Still open outside the code: TMDB's written position (Q-19) before releasing cloud AI, and the terms of each real source, which the administrator confirms when adding it.
- [x] **T9.2** Module skeleton and switch (EXT-01). **AC:** disabled: routes return 404, no schedules, no outbound requests; core tests pass with the module removed.
  Module `Sources` with the switch `sources.enabled` (environment, default off): disabled, `Routes.php` registers nothing (404), no job handler or schedule exists and the fetcher refuses; a test checks that no core code names the module. Enabled it offers `GET /api/v1/admin/sources/status` (administrators).
- [x] **T9.3** Guarded fetcher and access policy (EXT-09/10, X1). **AC:** SSRF, redirect and rebinding tests refused; robots, back-off and blocked states tested.
  `Modules\Sources\Fetch`: `Fetcher` with `UrlPolicy`, `AddressGuard`, `Resolver`/`Transport` seams, `Robots`, `HostLedger`; 111 tests with a fake network (X1 cases: private, loopback, metadata, IPv6, mapped and mixed answers, redirects to other hosts or internal addresses, loops, robots, crawl-delay, pacing, daily cap, 429/503 back-off, 401/403/451 and challenge pages, size and content type). The ledger is in memory until the sources table exists (T9.4); the live X1 run against real DNS and the answers of T9.1 are still open.
- [x] **T9.4** WordPress REST, feed and structured-data adapters; official API adapter interface (EXT-02, X2). **AC:** order of the chain tested with fixtures; no AI configured needed.
  `Modules\Sources\Discovery`: `DiscoveryChain` (official API the administrator chose, WordPress REST, feeds announced on the front page or configured, JSON-LD), `ItemValidator`, `TitleParser`, `OfficialApiAdapter` interface (none built in); a block, back-off or cap stops the chain and nothing asks an AI. Tables `external_sources`, `external_items`, `source_hosts` (the fetcher's ledger is now persistent). Not yet: microdata, Open Graph and sitemaps; a job and screens that run a source (T9.8, T9.11).
- [x] **T9.5** Rule schema, interpreter, validation and versions (EXT-03/04). **AC:** disallowed operations rejected; rollback works; stored rules reused with zero AI requests.
  `Modules\Sources\Rules`: `RuleSchema` (schema 1; page types movie, show, season and episode lists; `detail` is not interpreted yet), `CssToXPath` (the CSS subset only), `FieldParsers`, `RuleInterpreter` (bounded in items and time), `RuleValidator` (schema, count, required fields, plausibility, dates, agreement with known items, time). `RuleSetRepository`: versions per source and page type, candidates that failed validation are kept as rejected, activation by an administrator, one active set, rollback to the previous or a named version. `RulesAdapter` is the chain's last method; the module has no AI code at all, so stored rules run with zero AI calls. Tables `extraction_rule_sets`, `page_samples`.
- [x] **T9.6** AI provider adapters, key storage, limits and cost (EXT-06/07, X3). **AC:** faked provider tests; budget stops calls; keys never appear in logs or responses.
  `Modules\Sources\Ai`: `AiProvider` with `OpenAiCompatibleProvider` (OpenAI, DeepSeek, any compatible address), `AnthropicProvider`, `GeminiProvider` (key in a header, not the address), `OllamaProvider`; `AiProviderFactory` (cloud kinds reach only their own host, `CurlAiHttp`; the other kinds use the administrator's address); `KeyVault` (keys sealed with `encryption.key`, never returned by any listing); `AiGate`, the only way to a model: the source must allow AI, the provider must be enabled, and input size, requests per source and day, requests and tokens per month and the monthly budget (zero by default; free local models pass) are checked before anything is sent. Use is recorded as counts, cost and an error code only. Tables `ai_providers`, `ai_requests`. All provider formats are tested on scripted answers only: real calls with real keys remain **(validate)** (X3).
- [x] **T9.7** AI analysis and injection defences (EXT-03/09, X4). **AC:** injection corpus causes no setting change and no accepted invalid rule.
  `Modules\Sources\Analysis`: `PageReducer` (drops head, scripts, styles, comments, forms, inputs, frames, hidden elements and every attribute except structural ones with name-like values; addresses lose query strings except paging; text cut to 80 characters; repeated siblings thinned; size ceiling; layout fingerprint), `AnalysisPrompt` (fixed instructions, pages between markers with a random token per request, lookalike markers removed in text, entity and tag form, no tools, no key, no page address), `RuleAnalyzer` (sample through the fetcher, estimate, analyse: the answer must satisfy the rule schema and the validation on the samples and is stored only as a candidate or rejected record, never activated). `AnalysisTest` holds the corpus: hostile pages (comments, scripts, hidden inputs and elements, attributes, forged markers, visible commands) and 15 hostile answers (settings, extra keys, XPath, code, templates, wrong page type, non-JSON, rules matching nothing); after each, sources, providers, hosts and settings are identical and no rule set is active. Real models are not in the corpus: running it against two cloud providers and a local model is X3/X4 with real keys **(validate)**.
- [x] **T9.8** Scheduling and self-healing (EXT-05/08, X5). **AC:** errors never trigger AI; layout change does after two runs; cool-down and attempt limit tested.
  `Modules\Sources\Scanning\SourceScanner` and the jobs `schedule_sources` (every 5 minutes) and `scan_source` on the separate queue `sources` (`jobs:work --queue sources`); both are registered only while `sources.enabled` is on. Per-source interval (default 12 h, minimum 1 h) with up to 10 % jitter. Network failures, 5xx, 429 and back-offs are recorded as `error` runs and retried later; a block stops the source (`blocked`) until an administrator resumes it; neither ever reaches the AI. A run that found nothing usable, or less than 30 % of the last good run's items (baseline of at least 5), is bad: the active rules are marked degraded (and stay in use, the chain having tried every method first), and only the second bad run in a row asks for new rules. The result is a candidate, or is activated by itself only when `auto_activate` is set for the source and it agrees with the known items (Q-20, off by default). A failed regeneration starts a cool-down (6 h times the attempt) and the third leaves the source `needs_attention`; no request is sent during the cool-down, while a candidate waits, or after the limit. Items are only added, never removed. Migration adds the health columns of `external_sources` and `source_scan_runs`. Still to come: the screens that show runs, set the provider and resume a source (T9.11).
- [x] **T9.9** Following and episode status with watch history (EXT-11/12). **AC:** status derivation tested per profile; degraded scans remove nothing.
  `Modules\Sources\Tracking`: `SeriesTracking` (follow a library show or a show by name, unfollow, overview and view per profile), `TrackingRepository`, `EpisodeStatus` (pure rules: available, upcoming, newly published for 14 days, missing; the source's date wins over the library's), `FollowView` (every expected episode, next to watch, new since the last one watched, gaps before an episode in the library; specials only when the profile includes them). Source items are matched to followed shows by folded name: one match is assigned, several or missing numbers go to `review`, a name nobody follows stays `pending`. A show followed by name takes the library show of the same name once exactly one exists. Expected episodes are only added or completed by `refreshAll`, which `scan_source` runs after each scan, so a degraded or empty scan removes nothing; watch state is read from the profile's own `playback_progress` and copied nowhere. Migration adds `tracked_series`, `tracked_episodes` and `series_follows`. Screens and endpoints come with T9.11.
- [x] **T9.10** Authorized downloads and import (EXT-13). **AC:** every condition in design §10 tested; no overwrite; no write outside the import root.
  `Modules\Sources\Downloads`: `DownloadPolicy` (module and downloads on; the source authorized by an administrator with a recorded basis; an address from an API, WordPress REST or a feed needs no approval, one from HTML rules is approved per download; the host on the source's download list), `DownloadWorker` (quota, size limit and free space, then `Fetcher::download` into staging, then size, type by content, optional checksum and FFprobe, then a new name in the import root), `ImportRoot` (new files only: a hard link or an exclusive `x` copy, so an existing name is never replaced; sanitized names; links out of the root are not followed; refuses a root that overlaps another media root and a staging folder inside one), `ImportNames`, `MediaSniffer`, `DownloadRepository` (also queues the missing episodes of followed shows from authorized sources). Jobs `schedule_downloads` and `download_file` exist only when `sources.downloadsEnabled` is on. `Fetcher::download` and the transport write to a new file under every rule of `get`. `SourceRepository::authorizeDownload` and `revokeDownload` are for an administrator's screen (T9.11). Imported files appear in the library through the normal scan of the folder that holds the import root. Migration adds `download_tasks` and `external_items.found_by`. Not tested against real sources or a real FFprobe **(validate)**.
- [x] **T9.11** Admin and profile interface. **AC:** nothing visible while disabled.
  Admin *Sources* (`/admin/sources`, tabs Sources and AI) and the profile page *Following* (`/following`). Routes, navigation and menu entries exist only while `sources.enabled` is on: the module adds its entries through the events `admin.navigation` and `profile.menu` (the core renders what is offered and does not know the module). Administrators add a source (terms confirmed, password asked, starts off), set its interval, allowed hosts, feeds, rule pages, AI permission and provider, resume a stopped or needs-attention source, scan it now, see recent runs and items, review rule versions with their validation report and a preview, and activate, reject or roll back; authorize or withdraw downloads (basis and hosts) and approve a download. The AI tab adds providers (the key is write-only and never shown or logged), switches them, replaces keys and sets the budget and limits. Every change asks the password and writes an audit event (`sources.*`). A profile follows a show by name, sees the next episode, what is new, what is missing and each episode's state, and unfollows or includes specials. Tests in `SourcesInterfaceTest`.

## Phase 10 — SQLite (decided 2026-12-08 by the owner; ADR-18)

PostgreSQL leaves the application. Work in this order; each task is its own pull request, and the full test suite must pass on the database it targets before the next one starts.

- [x] **T10.1** Connection to SQLite. **AC:** the application connects to one SQLite file with WAL, `busy_timeout`, foreign keys and `synchronous=NORMAL`; `pms_fold` and a `REGEXP` function exist on every connection; a statement with `RETURNING` is refused.
  `App\Database\Sqlite` (a custom CodeIgniter driver on top of the framework's SQLite3 one) and the group `Config\Database::$sqlite`; `Folding::fold` is the PHP twin of `pms_fold` (lower case, accents removed, Turkish and Nordic letters mapped). `tests/database/SqliteConnectionTest.php`. PostgreSQL is still the default connection and the test database until T10.6; the test base and CI move then, because the SQL does not run on SQLite yet. `RETURNING` cannot be used with PHP's SQLite3 extension (it runs the statement twice), which changes T10.3 and T10.5: the 18 files that use it read ids with `insertID()` or `SELECT` inside `BEGIN IMMEDIATE`.
- [x] **T10.2** Schema: the 27 migrations rewritten for SQLite (types, identity, JSON checks, timestamp convention). **AC:** migrate from empty and roll back; `docs/DATABASE.md` updated; no migration refers to PostgreSQL. *Done as one baseline file per module (`modules/*/Database/Sqlite/schema.sql`), chosen by the driver inside the existing migrations; the PostgreSQL code in them is deleted in T10.9, when PostgreSQL leaves, so the application keeps running on it until then. Search tables and indexes are T10.4.*
- [x] **T10.3** Job queue and locks. **AC:** claim with `BEGIN IMMEDIATE`, `SELECT`, then `UPDATE` (no `RETURNING`); no advisory lock left; a test with two workers claims each job once; the scanner and the worker run together without "database is locked" errors under load. *Done: `JobQueue`, `Scheduler` and `JobMonitor` run on both databases through `App\Database\Dialect` (clock, intervals, epoch) without `RETURNING`; `App\Database\Locks` replaces the five advisory locks; the Jobs tests pass on SQLite (`database_tests_DBDriver=App\Database\Sqlite`), four processes claim 200 jobs once each with heartbeats; the PostgreSQL-only lock tests are skipped there.*
- [ ] **T10.4** Search and folding. **AC:** title, people, collection and subtitle search return what they returned before (same fixtures, same order where it was defined), with and without diacritics, and tolerate typos as before.
- [ ] **T10.5** JSON columns and the remaining PostgreSQL SQL in repositories (`::` casts, `DISTINCT ON`, `array_agg`, `string_agg`, intervals, `date_trunc`, `extract(epoch ...)`, `ON CONFLICT` forms). **AC:** no PostgreSQL-only syntax in `modules/` or `app/`.
- [ ] **T10.6** Every test on SQLite. **AC:** the whole suite passes; `composer cs` and `composer analyse` clean; the Health checks and `pms:doctor` describe SQLite (file, size, WAL, free space).
- [ ] **T10.7** Backup and restore for SQLite (`deploy/backup/`). **AC:** consistent copy with `VACUUM INTO` or the backup API while the application runs; checksums; restore rehearsed.
- [ ] **T10.8** One-time import of the live PostgreSQL database into SQLite. **AC:** every table copied with row counts compared, sessions and playback grants left out, run on a copy of the live data first.
- [ ] **T10.9** Docker image and aaPanel without PostgreSQL. **AC:** `docker/aio` has no PostgreSQL; the first start creates the file and runs the migrations; `compose.yaml` (development) and CI follow; `docs/DEPLOYMENT.md`, `CLAUDE.md` and the license table updated (SQLite is public domain).
