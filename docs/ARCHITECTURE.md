# Architecture

Status: **Approved on 2026-12-04** as the basis for the Phase 1 proof of concept. Decisions marked **PoC** in §6 remain subject to its results. Related: [DATABASE](DATABASE.md), [API](API.md), [STREAMING](STREAMING.md), [SECURITY](SECURITY.md), [DEPLOYMENT](DEPLOYMENT.md).

## 1. Overview

A modular monolith on CodeIgniter 4. Nginx serves all bytes, PHP-FPM handles requests, one SQLite file holds all state (including the job queue), and two small CLI processes do background work. No Redis, no message broker, no Node runtime, no file watcher daemon.

```mermaid
flowchart LR
  B[Browser / Web player] -->|HTTPS| N[Nginx]
  C[Google TV / Cast receiver] -->|HTTPS + grant token| N
  N -->|FastCGI| P[PHP-FPM · CodeIgniter 4]
  P -->|X-Accel-Redirect| N
  P --> DB[(SQLite file)]
  W[jobs worker · spark] --> DB
  S[stream supervisor · spark] --> DB
  W --> T[TMDB API]
  W --> U[SubDL API]
  W --> G[FFprobe · GuessIt]
  S --> F[FFmpeg]
  F --> K[(HLS / subtitle cache)]
  N --> K
  N --> M[(Media folders · read-only)]
  W --> M
  F --> M
```

## 2. Processes

| Process | Role | Runs external binaries |
|---|---|---|
| Nginx | TLS, static assets, internal file delivery | no |
| PHP-FPM | Pages, JSON API, authorization, playback decisions | **no** |
| `spark jobs:work` | Scanning, probing, recognition, metadata, subtitle conversion, cleanup | FFprobe, GuessIt, FFmpeg (subtitles) |
| `spark stream:supervise` | Starts, monitors, throttles and stops FFmpeg streaming processes | FFmpeg |
| scheduler: `spark jobs:schedule` | Enqueues periodic work once a minute | no |
| SQLite file | All persistent state | no |

Keeping process execution out of PHP-FPM means the web tier never needs `proc_open`, and long FFmpeg runs never occupy FPM workers. PHP-FPM asks for a stream by writing a `playback_sessions` row and notifying the supervisor (the supervisor polls the table).

## 3. Modules

CodeIgniter modules under `modules/`, namespace `Modules\<Name>`, each with its own `Config/Routes.php`, controllers, services, models, migrations, language files, views and tests. `app/` holds only the shell: layout, filters, configuration and shared support.

| Module | Responsibility | May depend on |
|---|---|---|
| `Identity` | Accounts (Shield), the one identity per account, avatars, browser sessions (six months), device tokens, pairing, two-factor sign-in (TOTP, recovery codes, challenges; ACC-03) | — |
| `Access` | Invitations, email login codes, grants and member limits, per-instance SMTP and reCAPTCHA, app credentials (refresh), native sign-in (PKCE), host recovery, the mobile contract v2, the sign-in gate that asks Identity's two-factor service on every path (`AccessLogin`) | Identity, Catalog |
| `Jobs` | Queue, scheduler, worker, job status | — |
| `Library` | Libraries, ownership and sharing, folder access, scanning, media files, FFprobe, subtitle discovery | Identity, Jobs |
| `Catalog` | Movies, shows, seasons, episodes, recognition mapping, manual correction, queries of lists and title search | Identity (audit log), Library, Jobs |
| `Metadata` | TMDB client, images, people, refresh and expiry | Identity, Library (who may see a picture or title), Catalog, Jobs |
| `Activity` | Progress, history, watched state, next episode, notifications of the header bell (favorites and watchlist API unused) | Identity, Library, Catalog |
| `Browse` | The pages a viewer browses: home, movie and show lists with filters and *Surprise me*, collections, title pages, search, viewing history, and their buttons. No tables of its own | Identity, Library, Catalog, Metadata, Activity, Discovery |
| `Discovery` | Suggestions of movies and shows the server does not have: the scoring rules, the `build_suggestions` job, the stored lists, the Discover, Wanted and Hidden pages | Identity, Library, Catalog, Metadata, Activity, Jobs |
| `Playback` | Capability profiles, decision engine, grants, stream supervisor, subtitles, seek-bar pictures and the frames of episodes without a picture (it writes the stream caches; Library writes nothing), Cast | Identity, Access (a member's limits), Jobs, Library, Catalog, Activity |
| `Subtitles` | Subtitle search and download from the internet: provider adapters (`SubtitleProvider`), the `search_subtitles` and `download_subtitle` jobs, cached results, storage of downloaded files, the "Find subtitles" panel. The player and the title pages include its view `finder`; no PHP class of it is used outside the module | Identity, Jobs, Library, Catalog, Playback |
| `Admin` | Administration pages, runtime settings, the health check (`pms:doctor`, `health_check` job) and integrations: the scan trigger for Sonarr and Radarr (ADM-08) and notification targets, ntfy and webhooks (ADM-09); the import of watch history from Jellyfin, Emby and Plex (ADM-10); calls other modules' services | all |

Rules:

- Dependencies point only in the direction listed; no cycles. `Library` announces changes through CodeIgniter Events, which `Catalog` consumes.
- `tests/feature/ModuleDependenciesTest.php` holds the same table and reads every module file (classes and views, not tests or comments) for the names of other modules. A use the table does not allow fails it. The places that go against the table today are listed there as `KNOWN` (the *Find subtitles* panel included by `Browse` and `Playback`); nothing may be added to the list, and an entry must be removed once its file is fixed.
- What the administration pages of every module share is part of the shell: the menu (`app/Views/components/admin-nav.php`, which lists the pages of all modules and asks `Admin`'s services for its numbers and warnings) and the base controller `App\Controllers\AdminController` (the account, the password confirmation, the page's common data). A module's administration page uses these, never `Admin`. So is the password field asked for before a change that needs it (`app/Views/components/password-confirm.php`), the reading of posted form fields (`App\Controllers\ReadsInput`), which controllers of every module use, and `App\Support\Refusal`, the base of every module's refusal (`IdentityException`, `AccessException`), which a controller turns into a message or a problem document without knowing the module.
- A large module groups its services by subdomain. `Playback/Services`: `Sessions` (playback sessions and the check behind each request), `Grants` (tokens and media paths), `Decision` (the engine and what feeds it), `Hls` (the supervisor and FFmpeg), `Captions` (subtitle conversion and delivery; finding subtitles online is the `Subtitles` module), `Cast`, `Remote` (phone remote, watching together) and `Thumbnails`.
- Controllers are thin. Business rules live in services. Database access lives in models/repositories.
- A module reads another module's data through its services, not its tables.
- Exception: Catalog's list query reads Library's file, stream and subtitle tables, read-only, for the BRW-05 filters; and its list of titles waiting for metadata reads, read-only, the paths of their files and the NFO records Library stored for them (`media_nfo`, `media_file_nfo`), for the record ids they give (REC-08).
- Lists combine what several modules know: `Activity` (watch state) and `Metadata` (genres, people) hand `Catalog`'s list query sets of title ids, and `Browse` puts the answers together. Visibility is decided by `Catalog` and `Library` alone, a member's age limit (PRO-05) included: `VisibleScope` carries it in the scope of every catalog statement and `PlayableFiles` asks `FileGate` on every playback request. Grants of single movies, series and collections (PRO-04) reach playback the same way: for a file of a library the account does not see, `PlayableFiles` asks `FileGate` whether those grants give every title the file plays, by `Catalog`'s own rule (`TitleRepository::grantedTops()`).
- Where a module shows something from one that depends on it, it declares the interface and the other registers an implementation through its `Config/Registrar.php`: `Catalog` declares `Artwork` and `EpisodeStills` (the frames `Playback` takes), `Metadata` provides them; `Library` declares `FileGate` (which files an age limit leaves playable, and which files grants of single titles give), `Catalog` provides it (`RatedFiles`).
- Interfaces are introduced only at real seams: `MetadataProvider`, `FilenameParser`, `MediaProber`, `ProcessRunner`. They exist so tests can fake external systems.

**File lookup.** The framework would look for each helper, language file and configuration in every module on every request. `App\Autoload\ModuleFileLocator` asks a module only for what it can hold: modules have no helpers, their language files are named after them, and the configurations they own are listed in the class. A module that gains such a file must be added there; `tests/feature/ModuleFileLocatorTest.php` fails otherwise.

## 4. Key flows

**Scan:** schedule or admin → `scan_library` job → walk folders → diff against `media_files` → external subtitles and NFO files next to every present video → for new/changed files: FFprobe, then a batched GuessIt call → `Catalog` creates or links titles → a `fetch_metadata` job → TMDB.

**NFO files (REC-08):** `Library` finds them while walking (`FolderWalker` lists `*.nfo` beside videos, with the same ignore rules) and `NfoDiscovery` gives each present video its own NFO (`<name>.nfo`, else `movie.nfo` in its folder) and its show's (`tvshow.nfo` in its folder or the nearest one above, inside the library folder). Only NFO files some video uses are read, and only when new or changed (size and modification time); `NfoParser` turns them into ids, title, original title, year, plot, content rating and episode numbers (hardening in [SECURITY](SECURITY.md#files-and-processes)). A video whose NFO appeared, changed or went is handed back to linking like a renamed file (unless a person decided it) and announced as changed. A folder that is not walked, or a part that cannot be examined, keeps what was read. `FileMatching` hands the NFO data to `Catalog` with each pending file; `Catalog`'s `NfoRecognition` decides what it means: a movie NFO's title and year, or a `tvshow.nfo`'s, replace GuessIt's, except in an NFO without any id whose title reads like a release name (an episode code, or two release tags such as `S01`, `720p`, `WEB-DL`, `x264`): media managers write those for folders they could not identify, and such an NFO is not used at all; an episode NFO whose `<episodedetails>` all name a season and episode, in one season, replaces the numbers; a name GuessIt could not read is linked when the NFO says enough. The plot is kept as `titles.recognized_overview` and shown while no source describes the title. The content rating (`AgeRatings::written()` reads forms such as `Rated PG-13`, `DE-16` and `US:R / GB:15`) is kept as `titles.recognized_rating` with its age and used while no source gives a rating of a known age. For the lookup, `Catalog` reads the ids of the NFO files of a movie, or of the `tvshow.nfo` of a show's episodes, and `MetadataSync` uses them in this order: TMDB id (`movie/{id}` or `tv/{id}` directly; an id TMDB does not know is passed over), IMDb id (`find/{id}`, before an id written in a path), TVDB id of a show (`find/{id}?external_source=tvdb_id`), then the search as before. A record another title of the library holds is not used. Server-wide setting `pms.readNfo` (default on): off, the next scan forgets every NFO record and hands their videos back. Local artwork in the media folders is not read (T12.9).

`Library` announces results with the CodeIgniter event `library_files_changed` (payload `Modules\Library\Events\LibraryChanges`: library id and the `media_files` ids added, changed, moved, missing, restored or removed), after the rows are committed and once per batch. A listener runs inside the scan job, so it should only enqueue work, must accept repeats, and must not rely on the event alone: `media_files.match_status = 'pending'` is the durable list of unlinked files. The scheduler queues `schedule_library_scans` every 5 minutes, which queues a scan for each library whose interval has passed.

**Catalog linking:** the `Catalog` listener only queues a `catalog_link` job, one per library at a time; every 5 minutes `schedule_catalog_links` queues one for each library with pending files, which covers an announcement that arrived as a job was finishing. The job asks `Library` (`FileMatching`) for the pending files, reads `parsed` the way the scanner does, and in one transaction per file takes the file off the pending list (only if it has not moved meanwhile) and creates or links its titles. Rules: [DATABASE](DATABASE.md#catalog-linking-rules). Pages ask `LibraryAccess` which libraries the account may see.

**Activity:** a player reports to `/stream/{token}/progress`; `Playback` checks the grant and hands profile, file and position to `Activity`, which asks `Catalog` for the movies or episodes the file plays. When linking moves a file to other titles, `Catalog` triggers `catalog_titles_replaced` (`Modules\Catalog\Events\TitlesReplaced`) **inside** its transaction and `Activity` moves the watch data with it ([DATABASE](DATABASE.md#activity-follows-moved-files)).

**Discovery:** `Activity` keeps likes, dislikes, hidden and wanted titles by TMDB id (`TasteMarks`) and announces `activity_taste_changed` (`Modules\Activity\Events\TasteChanged`) after a mark and when a title becomes watched. `Discovery` listens and queues `build_suggestions` for the profile a minute later (one per profile at a time), and a daily `schedule_suggestions` queues one for every profile active in the last 30 days. The build reads signals through `Activity`'s services, people, genres and recommendations through `Metadata` (`TitleFacts`, `CandidateFacts`), and what the account has through `Catalog`; it scores with the pure rules of `Discovery\Services\Rules` and stores the list. It asks TMDB nothing itself: it queues `fetch_person` and `fetch_candidate` (Metadata) within 200 requests a day per profile, and runs again ten minutes later with what they brought, or a minute later when the profile marked something while it ran. Pages read the stored list and apply marks and the catalog when they read it. Under a member's age limit (PRO-05) `AgeGate` decides, at the build and at every read, from the rating in the title's own record and those of the same title on this server; a build queues `fetch_candidate` for the best titles whose rating is not known, no more than the list has room for.

**Notifications:** `Activity` keeps them (`Notifications`). After linking, its listener of `catalog_titles_linked` asks `Catalog` (`addedSince`) for the movies and episodes the library gained in the last 30 days and stores those not announced yet; `Admin`'s update check hands it a newer version. Reading the list asks `Catalog` which titles the account may see now, so access is decided when the list is read, not when it was written. `Browse` shows the page and the menu under the bell.

**Scan trigger (ADM-08):** Sonarr, Radarr or a script posts to `/api/v1/integrations/scan` with the integration key; `Admin` (`ScanTrigger`) compares the paths it names, as text, with the folders of the enabled libraries and asks `Library` (`requestScan`) for incremental scans: of the library holding the path, or of every library of the sender's kind. It lives in `Admin` because the key is an administrator's setting and `Admin` may already use `Library`; a module of its own would need `Admin`'s base controller and menu from below.

**Notification targets (ADM-09):** `Activity` triggers `activity_notifications_recorded` (`Notifications::RECORDED`, no payload) when it stored new notifications, and `activity_title_requested` (`TitleRequests::ADDED`, the request's text) when a member asked for a title; it knows nothing of who listens. `Admin` listens: for new notifications it queues one `announce_notifications` job (deduplicated, 60 s later, so that the link jobs of one scan become one run; the scheduler also queues it every 15 minutes as a net), which reads `Notifications::since()` after its cursor (setting `Integrations.announcedThrough`) and queues a `deliver_notification` job per target and message; for a request it queues the deliveries at once. Only the worker sends (`NotificationSender`). Like the scan trigger it lives in `Admin`: the targets are an administrator's setting, the update check that also announces is already there, and the events keep `Activity` from calling upward.

**Watch history import (ADM-10):** *Admin → Import* keeps a run in `watch_imports` (`WatchImports`) with the address and key sealed; every step that reaches the other server is a `watch_import` job (payload: run id and step only), so PHP-FPM never contacts it: `users` (on the interactive queue) lists the source's users, `preview` and `apply` read the mapped users' played and started movies and episodes (`JellyfinSource` for Jellyfin and Emby, `PlexSource`; `SourceHttp`: http and https, 30 s timeout, 5 s to connect, no redirects, 64 MB per answer). `HistoryMatcher` finds the titles by the record numbers already stored, read through `Catalog` (`CatalogMetadata::recordIds()`: TMDB, and the IMDb and TVDB numbers of NFO files) and `Metadata` (`TitleFacts::imdbIds()`), episodes by show, season and number through `Catalog::episodesOf()`; nothing asks TMDB. `Activity` owns the writes: `ProgressService::import()` keeps only titles the mapped account may see (`Catalog::contexts()`), decides each with `ImportMerge` and stores progress in one transaction per account and kind; the preview is the same call as a dry run. It lives in `Admin` because only `Admin` may use `Catalog`, `Metadata`, `Activity` and `Identity` together, and the key is an administrator's setting. The scheduler queues the same job every hour with step `expire` to forget keys whose hour has passed.

**GuessIt integration:** `tools/guessit_batch.py` reads one JSON object per line on stdin and writes one result per line. One Python start-up per batch, no Python service. GuessIt only sees paths relative to the library folder. PHP then corrects the result: in TV libraries the folder above `Season N` or `Specials` names the show; "Part 2" before the year stays in a movie title, while `cd1`, `disc 1` or a part marker after the year makes a multi-part movie; a missing season is assumed to be 1 and flagged.

**Binaries:** `ProcessRunner`, in `Library` (which `Playback` may depend on), runs an argument array without a shell to its end, with a time limit, and refuses to run outside the CLI; a caller may pass a callback that runs while it waits (the subtitle job reports it is alive) and stops the program by throwing. The one other way to start a program is `Playback`'s `Hls\ProcessLauncher`, which starts FFmpeg in the background, with fewer rights (`setpriv`), for the stream supervisor to watch.

**Playback:** client sends its capabilities → decision engine picks a mode and tracks → a grant is created → client loads `/stream/{token}/…` → PHP validates and replies with `X-Accel-Redirect` → Nginx sends the file or segment. Whether the account may still play the file is asked of `Library` (`PlayableFiles`) on every request. Subtitles are converted by the `convert_subtitle` job. See [STREAMING](STREAMING.md).

**Corrections:** `Catalog`'s `CatalogCorrection` service changes links, files (through `FileMatching`) and locked fields; `Metadata`'s `TitleCorrections` wraps the decisions about records and deletes what was stored before. The TMDB search on the correction page is the one place PHP-FPM asks TMDB, once and with a short timeout.

**Metadata (`Metadata` module):** after linking, `Catalog` announces `catalog_titles_linked`; the listener queues one `fetch_metadata` job, and every 15 minutes `schedule_metadata` deletes what has grown too old (also without a token), removes unused picture files, queues pictures whose file is gone and queues a lookup if something waits. Without `pms.tmdbToken` nothing is asked. The job looks up waiting movies and shows, then the seasons of matched shows, then the description of each collection a movie belongs to (`belongs_to_collection` names it; `GET /collection/{id}` describes it; both are stored by `Catalog`), then downloads pictures into `<pms.cachePath>/artwork`. It writes titles through `Catalog`'s `CatalogMetadata` service. Pages get pictures from `GET /images/{id}`, which checks that the account may see the title, or a movie of the collection the picture belongs to, and lets Nginx deliver the file. Every stored record carries the time it was fetched (MET-04): after `metadata.refreshAfterDays` (150) it is fetched again, and what could not be refreshed by `metadata.expireAfterDays` (175, never more than 180) is deleted, rows and files (`MetadataRetention`). This needs the worker and the scheduler to be running.

**Artwork for apps:** the API turns a picture's `/images/{id}` into `/artwork/{value}` (`Artwork::signed()`, declared by `Catalog`, implemented by `Metadata`), signed for one account until a day boundary. `ArtworkController` serves it without a sign-in: `ArtworkSignature` checks the value, `ArtworkAccess` (also behind `/images/`) asks whether that account may see the title or collection now, and Nginx delivers the file ([SECURITY](SECURITY.md#signed-picture-addresses)).

- *Failures:* only `MetadataException` subtypes leave the provider, so a TMDB problem never changes the catalog (MET-06). Network errors, 408, 429 and 5xx are tried up to 3 times; a requested wait over 10 s is handed back to the caller. The job then gives itself back to the queue for later (the requested time for rate limiting, 5 minutes for an outage) without using up an attempt, and what it had not done stays waiting. A rejected token fails the job. An unusable answer about one title marks that title `failed`; it is asked again after 24 hours.
- *Matching (REC-05):* score = 80 % title similarity + 20 % year (one year off counts half); without a known year, 90 % of the title similarity. A match is applied only with title similarity ≥ 0.9, years at most 1 apart, score ≥ 0.9, a lead of ≥ 0.1 over the next candidate and no other title of the library already being that record. Everything else is stored with its candidates for review. Only the first search page is read. Thresholds are untuned **(validate)** against a real library.
- *What is asked for* (field names checked against real answers on 2026-12-18): one request describes a movie (`movie/{id}` with `credits,release_dates,videos,images,recommendations,translations` appended) or a show (`tv/{id}` with `aggregate_credits,content_ratings,external_ids,videos,images,recommendations,translations`); `include_image_language` and `include_video_language` keep the lists to the metadata language, English and wordless pictures. From it come, besides the title's own texts: the content rating (PRO-05: of `metadata.ratingCountry`, otherwise the United States; for a movie the theatrical release's certification, otherwise any non-empty one of that country; stored with the minimum age `Catalog`'s `AgeRatings` reads from it per country), tagline, status, network, next air date, original language and country, IMDb id, the official YouTube trailer (stored as its id; pages only link to it, nothing of YouTube is loaded), the logo, 20 recommendations, the photograph paths of the cast and the texts in the other interface languages. One more request per season and other language gives the episodes' translated names and summaries; an episode TMDB answers in the default language for is not a translation. `person/{id}` (with `translations`) is asked only by the `fetch_person` job, queued when a person's page is opened and their record is missing or older than `refreshAfterDays`. `collection/{id}` also gives the parts.
- *Recognition:* an NFO file's TMDB id is the record without a search; its IMDb id, or one in a file's path (`tt1234567`), is matched through `find/{id}`, and a show's TVDB id through `find/{id}?external_source=tvdb_id` (REC-08). A search result that is not a confident match has its three best candidates asked for every name they are known by (`alternative_titles,translations`, one request each) and is scored again: a file named as the title is called in another country then matches the record listed under its English name. The margin rule still files two equally good candidates for review.
- *Change lists:* the `tmdb_changes` job reads `movie/changes` and `tv/changes` once a day, from the day read last (the first time: yesterday; never more than 13 days back, TMDB answers for 14), about 100 pages of 100 ids a day for movies, capped at 400 pages a kind. Matched titles whose record is in the list are marked for a lookup, as *Refresh metadata* does. A corrected summary or a newly announced season arrives within a day; the refresh every `refreshAfterDays` stays as the net under it and as what keeps data inside the six-month limit. That the list names every changed record is TMDB's statement, not tested here **(validate)**.
- *TMDB behaviour* (official documentation read 2026-12-05): bearer token; rate limit "somewhere in the 40 requests per second range", HTTP 429 beyond it; at most 20 appended requests; image sizes `w500` (poster, logo), `w1280` (backdrop), `w300` (still) and `w185` (portrait) appear in the configuration example. Not documented there, so **(validate)** with a real token: the key names of `append_to_response` results (assumed to equal the appended path), the error body, and a `Retry-After` header.
- *TMDB terms* ([API Terms of Use](https://www.themoviedb.org/api-terms-of-use), last updated 2023-10-20, read 2026-12-05): non-commercial use only; the notice "This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB." and the TMDB logo, less prominent than the application's own mark, unmodified, in an About or Credits section; nothing cached longer than 6 months; no derivatives; no use in connection with AI or ML. The FAQ shows a shorter notice; PMS uses the wording of the terms. Neither page mentions serving copies of images from one's own server; PMS treats images as cached content under the same limits **(validate)**.

## 5. Technology and licensing

Versions checked on 2026-12-04. Pin exact versions in lock files when Phase 1 starts and re-check then.

| Component | Version seen | License | Notes |
|---|---|---|---|
| PHP | 8.3 or 8.4 | PHP License | Required extensions: intl, mbstring, sqlite3, curl, fileinfo, gd; pcntl and posix for CLI. |
| CodeIgniter 4 | 4.7.6 | MIT | Requires PHP ^8.2. |
| CodeIgniter Shield | 1.5.0 | MIT | Released 2026-11-25. Version and license re-checked with Composer on 2026-12-04. |
| codeigniter4/settings | 2.4.0 | MIT | Required by Shield. |
| SQLite | 3.46 (the PHP image's); 3.27 or newer for `VACUUM INTO` **(validate)** | Public domain | One file, WAL mode, `VACUUM INTO` for backups. Nothing of PostgreSQL is left: no `pgsql` extension, no import (removed 2026-12-18). |
| bacon/bacon-qr-code | 3.1.1 | BSD-2-Clause | QR code of the authenticator link on the two-factor setup page (ACC-03), rendered as SVG on the server; no image extension, no CDN, no JavaScript. Requires `dasprid/enum` 1.0.7 (BSD-2-Clause) and `ext-iconv`. Maintained (release 2026-04-05); license and versions checked with Composer on 2026-12-21. Typing a 32-character key on a phone is the alternative this saves. |
| Bootstrap | 5.3.9 | MIT | Vendored in `public/assets/vendor/` with its license; no CDN. The bundle includes Popper (MIT) for dropdowns. |
| hls.js | 1.7.4 | Apache-2.0 | Vendored in `public/assets/vendor/hls.js/` with its license. Loaded only for HLS playback where Media Source is available; native HLS in Chromium cannot seek a growing playlist (STREAMING §10). |
| JASSUB | 2.5.38 | MIT (wrapper) | Vendored in `public/assets/vendor/jassub/` from the npm tarball, runtime files only, with `NOTICE.md` (versions, sources and the changes: import specifiers made relative, `rvfc-polyfill` and `throughput` replaced by small stubs of ours). Renders ASS/SSA subtitles with their styles in the web player; loaded only when such a subtitle is shown (STREAMING §7). Added 2026-12-21. |
| libass and its libraries as WebAssembly (in JASSUB) | as built for JASSUB 2.5.38 | `LGPL-2.1-or-later AND (FTL OR GPL-2.0-or-later) AND MIT AND MIT-Modern-Variant AND ISC AND NTP AND Zlib AND BSL-1.0` (as the package declares) | `dist/wasm/*.wasm` and their Emscripten loaders, unmodified; runs in the visitor's browser, in a worker. The LGPL-2.1 parts can be rebuilt from the upstream repository and replaced (NOTICE.md). FreeType is used under the FTL, whose credit line is in NOTICE.md. |
| abslink | 1.3.1 | Apache-2.0 | Required by JASSUB (messages between the page and its worker). Vendored with JASSUB; the package ships no license file, so the standard Apache-2.0 text is added beside it. |
| lfa-ponyfill | 1.1.1 | MIT | Imported by JASSUB's worker for Google Fonts lookups, which the player turns off (`queryFonts: false`); its font list (`fonts.json`) is not shipped. No license file in the package: the MIT text with the named author is added. |
| Liberation Sans (JASSUB's default font) | 2.00.5 | OFL-1.1 | `dist/default.woff2`, the fallback for every font a subtitle names, read from the font's own name table; license text beside it. Fonts attached to MKV files are not used yet (T12.12). |
| rvfc-polyfill | 1.0.8 | GPL-3.0 | **Not shipped**: a JASSUB dependency whose license does not fit a vendored MIT/Apache front end. JASSUB's import of it points to an empty module of ours; the player offers styled subtitles only where the browser has `requestVideoFrameCallback` itself. `throughput` (MIT, CommonJS, debug statistics only) is replaced by a stub for the same build-free reason. |
| GuessIt | 4.5.5 | LGPL-3.0 | Python ≥ 3.10. Installed unmodified in a virtualenv, run as a separate process. |
| GuessIt's dependencies: rebulk, babelfish, python-dateutil, tzdata | 6.0.4, 0.6.1, 4.0.0, 2026.6 | MIT, BSD-3-Clause, BSD-3-Clause, Apache-2.0 | Installed with GuessIt in the same virtualenv, unmodified. Pinned in `tools/requirements.txt` so every image reads names alike. Licenses checked with pip on 2026-12-22. |
| FFmpeg / FFprobe | distro build, ≥ 6.1 proposed | LGPL 2.1+, GPL when built with GPL parts such as libx264 | PMS runs the installed binary and does not redistribute it. Publishing a Docker image that contains it would be distribution and needs a license review. |
| PHPStan | 2.4.0 | MIT | Development only: static analysis (`composer analyse`). License and release checked with Composer on 2026-12-05. |
| PHP_CodeSniffer | 4.0.4 | BSD-3-Clause | Development only: PSR-12 check (`composer cs`). Maintained by PHPCSStandards. Checked with Composer on 2026-12-05. |
| Node.js | 22 or newer | MIT | Tests only: unit tests of the player scripts with the built-in runner (`node --test`), no packages and no build step. Added 2026-12-06. |
| VAAPI drivers `mesa-va-drivers`, `intel-media-va-driver` | distro build (trixie 25.0.7, 25.2.3) | MIT; Intel's also BSD-3-Clause | Optional (`PMS_VAAPI=true`, off by default): hardware video conversion with Intel or AMD graphics. Unmodified distribution packages; the image is built on the user's machine and not published. Added 2026-12-10, not run on hardware. |
| Nginx | stable | BSD-2-Clause | |
| Caddy | 2.x (the `caddy:2` image's binary, copied into the all-in-one image) | Apache-2.0 | Only runs when `PMS_TLS_DOMAIN` is set: gets and renews the Let's Encrypt certificate and fronts Nginx. Its Go dependencies are Apache-2.0, MIT and BSD; the binary is copied from the official image, not rebuilt. |
| Supervisor | distro build (4.x) | BSD-style (Repoze/ZPL) | Runs the processes inside the all-in-one image (`docker/aio/`); installed from the distribution, not modified. The image is built on the user's machine and not published. |
| util-linux `setpriv` | distro build (2.41 in the development image) | GPL-2.0-or-later | Part of the base Linux system; run as a separate program by the stream supervisor, not redistributed. |
| TMDB API | v3 | TMDB API Terms | Non-commercial only; attribution notice and logo; no caching beyond 6 months; no derivatives of TMDB content; no AI/ML use. Terms read 2026-12-05 (§4). |
| SubDL API | v1 | SubDL Terms of Service (2026-09-06) | Free API key, used by the operator of the server for the server's own users, or one key per user: allowed. A free key must not power a shared commercial service. No scraping, no bypassing limits. Terms read 2026-12-07 (§APIs, automation, and scraping). Subtitle files carry the rights of their authors; PMS keeps them for the household only. |
| Google Cast SDK | hosted by Google | Google Cast SDK Terms | Loaded from `gstatic.com` only when casting is enabled, never self-hosted. US$5 developer registration for a custom receiver. UI rules for the Cast button; casting only on user action. |
| Docker Desktop | current | Docker Subscription Service Agreement | Development only; check that personal use qualifies as free. Not re-verified in this review. |


New dependencies require: a stated need, a license check, maintenance check, and an entry in this table.

## 6. Architectural decisions

| ID | Decision | Rationale | Alternative | Validate |
|---|---|---|---|---|
| ADR-01 | Modular monolith with CI4 modules | Simple deployment, clear boundaries | Flat `app/` | review |
| ADR-02 | Database-backed job queue (`BEGIN IMMEDIATE` on SQLite; first built on PostgreSQL `FOR UPDATE SKIP LOCKED`) | No extra service; progress, de-duplication and cancellation under our control | `codeigniter4/queue`, Redis | review |
| ADR-03 | Shield for account authentication; custom identity layer (profiles and PIN were removed in contract revision 2) | Do not hand-roll password auth | Fully custom | PoC |
| ADR-04 | Opaque grant tokens in the URL path, stored hashed | Works for Cast (no cookies), revocable, relative HLS URLs inherit it | Signed stateless URLs, Nginx `secure_link` | **PoC** (works locally, T1.4) |
| ADR-05 | PHP authorizes, Nginx delivers via `X-Accel-Redirect` | Revocation and per-profile checks; no bytes through PHP | `auth_request`, `secure_link` | **PoC** (works locally; cost per segment still open) |
| ADR-06 | HLS with fMP4 segments for remux and transcode | Seekable, works with hls.js and Cast; HEVC is not supported by Cast in MPEG-TS | Progressive fMP4 pipe, pre-remuxed MP4 file | **PoC** (works locally, T1.5; seeking while producing works with hls.js) |
| ADR-07 | A dedicated stream supervisor process | PHP-FPM never spawns processes; central limits and cleanup | Spawning from FPM | **PoC** (works locally, T1.5) |
| ADR-08 | Start Cast with the Default Media Receiver, expect to need a custom receiver | The default receiver cannot report progress to PMS itself (CST-04) | Custom from day one | **PoC** |
| ADR-09 | Single `titles` table for movies, shows, seasons and episodes | Real foreign keys for progress, favorites and credits | One table per kind with polymorphic references | review |
| ADR-10 | Server-rendered views plus vanilla JS modules and a JSON API; no build step | Low complexity; the API also serves a future TV app | SPA framework | review |
| ADR-11 | Media paths live under allow-listed roots, each with a matching Nginx internal location | Keeps `X-Accel-Redirect` from exposing the filesystem | Alias to `/` | PoC |
| ADR-12 | Audio-only transcoding enabled by default, video transcoding disabled | Low cost, large compatibility gain (see Q-07) | Both disabled | accepted (Q-07) |
| ADR-17 | Subtitles from the internet come from SubDL's official API, behind a `SubtitleProvider` interface; OpenSubtitles is not used for now | See [ADR-17](#adr-17-subtitle-providers) | OpenSubtitles.com, Podnapisi, Addic7ed, scraping | **validate** with a real key |
| ADR-18 | SQLite replaces PostgreSQL as the only database (decided 2026-12-08) | See [ADR-18](#adr-18-sqlite-as-the-only-database) | Keeping PostgreSQL; both side by side | accepted (owner) |
| ADR-19 | Docker is the only installation target; aaPanel and native installs are dropped (decided 2026-12-09) | The owner runs production in Docker; templates nobody ran were a maintenance cost | Keeping the aaPanel templates "validate" | accepted (owner) |
| ADR-20 | Apps and televisions use the same `/api/v1` with a token per device (decided 2026-12-10) | See [ADR-20](#adr-20-device-tokens-for-apps-and-televisions) | Cookie sessions in apps; a separate client API | accepted (owner) |
| ADR-21 | The public demo is a read-only mode of the same application (`PMS_DEMO`, deny by default), run as an isolated second installation (decided 2026-12-23) | Refusals are explained and a new route is refused by default; no fork ([design](superpowers/specs/2026-12-23-public-demo-design.md)) | A proxy that allows only some requests; a demo reset every hour | accepted (owner) |

### ADR-17: subtitle providers

Research of 2026-12-07 against the providers' own pages (read in a browser; the sites refuse automated fetches). Requirement: a legitimate, documented API that a self-hosted, open-source application may use without secrets in its repository (SECURITY, Secrets) and without scraping (rule 9 of CLAUDE.md).

| Service | Verdict | Why |
|---|---|---|
| **Subs.ro** (`api.subs.ro`) | **Used** (added 2026-12-19) | Official public API v1.0 described at `subs.ro/api` (marked stable), with a key from the user's own account page and a daily query quota whose size the page does not state. Search by TMDB id, IMDb id, title or release name, with a language filter; the download is a ZIP file from the same host. Its results carry no season, episode or release name, and most shows come as season packs, so an episode is chosen from the archive by the numbers in the file names. Its terms (read 2026-12-19) do not mention APIs or automated use; the agreement forbids taking data from the site without consent, and the integrations of third parties (Stremio, Jellyfin, Kodi) are listed on the API page without comment. Used by the operator of the server for the server's own users, like SubDL **(validate: ask Subs.ro whether this is within their terms)**. |
| **SubDL** (`api.subdl.com`) | **Used** | Official REST API with a free key from the user's own account (2,000 requests a day); the terms of 2026-09-06 allow an application to use "the operator's own key for this server" or "each user bringing their own key" and forbid only a shared key behind a commercial service, pooling keys and bypassing limits. Search by TMDB id, name, season, episode, year and language; the download is an anonymous ZIP file from `dl.subdl.com` (300 downloads a day per address without a paid plan). It has no search by file hash. |
| **OpenSubtitles.com** | Not now | Official REST API, but its documentation and terms for integrators (2026-10-13) require **one API key per application, held by its developer** ("if you develop an application requiring users to create their own API key, we will ban its access"), a login of every user with their own account for more than 5 downloads a day per address, and a visible credit. A key cannot be kept out of a public repository and still be shared, and a per-user login would need passwords of a third party stored. It remains the best candidate if a later decision accepts a user-held OpenSubtitles login; the adapter interface leaves room (it would also add search by file hash). |
| Podnapisi, Addic7ed, Subscene-like sites | Rejected | No public API with terms for applications; using them would mean scraping pages, which CLAUDE.md rule 9 forbids. |

Consequences:

- Only the CLI worker talks to a provider (`search_subtitles`, `download_subtitle` jobs). PHP-FPM reads and writes the database and queues jobs; it makes no outbound request.
- The keys are the server settings `pms.subdlApiKey` and `pms.subsroApiKey` in `.env`, never in the repository, never in a log or a URL that is logged (Subs.ro's travels in a header). Without any key the feature is off and says so. With both, a search asks both and merges the results by how many words they share with the file name; a provider that fails does not hide the other's results, and a download goes to the provider named in the chosen result.
- SSRF guard: the HTTP client only accepts `https://api.subdl.com`, `https://dl.subdl.com` and `https://api.subs.ro`, no redirect, no port or user information; the SubDL download address is built from a path that must match `/subtitle/<id>.zip`, the Subs.ro one from a number. A client never sends a URL: it sends the id of a result of an earlier search of that file.
- Downloaded files are untrusted text: a size limit at the transfer, in the ZIP reader and in the store, a ZIP reader that never writes and uses no entry name as a path, only `srt`, `vtt`, `ass`, `ssa`, decoding and cleaning by the existing converter, and WebVTT output that the browser only displays as cues.
- Subtitles belong to the household copy of the server: they are kept in the application's storage, are not shared with other servers, and a file is only downloaded after someone chose it (no prefetching of a library).
- Not verified: live answers of Subs.ro with a valid key (the meaning of its language codes, the contents of its ZIP files, whether its download answers without a redirect, its daily quota) **(validate)**.
- Not verified: live answers of SubDL with a valid key (field names `language`/`lang`, wording of its error for an unknown title, its language codes beyond `BR_PT`) **(validate)**.


### ADR-20: device tokens for apps and televisions

**Decision (owner, 2026-12-10).** Native and TV clients use the web's JSON API with one Shield access token per device, which can be listed and revoked. A television connects with a code approved in a browser. Two scopes: `view` (televisions and paired devices) and `full`. One set of services and rules; sign-in and profile state have two storages, the browser session and the `devices` row (`ClientContext`). Rules: [SECURITY](SECURITY.md#devices); design and later stages: [client API](superpowers/specs/2026-12-10-client-api-design.md).

**Why not** the cookie session in apps (it ends after 7 idle or 30 total days, and cookies are unreliable in TV web apps **(validate)**) or a second, client-shaped API (duplicated rules).

### ADR-19: Docker only

**Decision (owner, 2026-12-09).** Production runs in Docker (`compose.prod.yaml`, the all-in-one image). `deploy/aapanel/` (Nginx, Supervisor and cron templates), its test and the aaPanel sections of `docs/DEPLOYMENT.md` are removed; rule 8 ("works natively under aaPanel") is replaced by "Docker only". `deploy/nginx/` stays as the Nginx include shared by the development stack and the image. `pms:doctor` and its `open_basedir` check stay: they are ordinary PHP checks. Git history holds the removed templates, should a native install ever be wanted again.

### ADR-18: SQLite as the only database

**Decision (owner, 2026-12-08).** PMS stores everything in one SQLite file. PostgreSQL is dropped from the application, the Docker image, the aaPanel setup and the tests. This replaces ADR-02's `FOR UPDATE SKIP LOCKED` queue and the `pg_trgm` and `unaccent` search.

**Why.** Installation: no database service to install, upgrade or back up separately; the data is one file in the data volume, copied with the SQLite backup API.

**What it costs.** SQLite has one writer at a time. In WAL mode readers do not block it, but every write transaction queues behind the one running; the scanner writes in small batches, the job queue claims jobs with `BEGIN IMMEDIATE`, and a `busy_timeout` makes the others wait. This suits a personal server (few simultaneous writers), not a large multi-user one. Every module's SQL, the 27 migrations and all tests move. The plan is [Phase 10](../TASKS.md).

**Replacements (checked in the PHP image: SQLite 3.46, FTS5, trigram tokenizer, JSON functions, upserts, `createFunction`).**

| PostgreSQL | SQLite |
|---|---|
| `jsonb` | `TEXT` with `CHECK (json_valid(...))`, read with `json_extract` / `json_each` |
| `timestamptz`, `now()` | `TEXT` in UTC (`strftime('%Y-%m-%dT%H:%M:%fZ','now')`) or integer epoch; one convention for all tables |
| `generated always as identity` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `CHECK` enumerations | unchanged |
| `pg_trgm` (fuzzy name search) | the SQLite function `pms_word_similar`, a PHP port of `word_similarity` (T10.4); FTS5 with `tokenize='trigram'` as a prefilter if a library outgrows it (20,000 titles: 0.5 s worst case) |
| `unaccent`, `pms_fold` | `pms_fold`, a PHP function registered on each connection (`Folding::fold`) |
| `FOR UPDATE SKIP LOCKED` | `BEGIN IMMEDIATE`, then `SELECT` the job and `UPDATE` it (one writer, so nobody else can claim it in between) |
| `INSERT/UPDATE ... RETURNING` | not usable: PHP's SQLite3 extension runs such a statement twice when the result is read (checked on PHP 8.4, SQLite 3.46), so the driver refuses it. Read the id with `insertID()`, or `SELECT` inside the transaction |
| `pg_advisory_xact_lock` | `BEGIN IMMEDIATE` (one writer) or a lock row |
| `DISTINCT ON`, `array_agg`, `string_agg` | window functions, `group_concat` |
| `interval`, `date_trunc`, `extract(epoch ...)` | `strftime`, `unixepoch()` |
| `pg_dump` backup | `VACUUM INTO` or the backup API, with the checksums of the current script |

**Transactions (T10.3).** Every transaction of the application begins `BEGIN IMMEDIATE` (`App\Database\Sqlite\Connection`): a deferred one that reads and then writes fails at once with "database is locked" when another writer committed in between, an immediate one waits its turn (`busy_timeout` 5 s). Code inside a transaction is therefore exclusive, which replaces the advisory locks (`App\Database\Locks`). The price: a write transaction must stay short. A job handler does not keep one open across slow work (file reads, FFmpeg, network), or the worker's heartbeat and every web request that writes wait behind it.

**Data on the live server.** A one-time import tool existed (T10.8); the owner did not need the PostgreSQL data, and the tool was removed on 2026-12-18 with the last of PostgreSQL.

## 7. Technical risks

Likelihood and impact: H/M/L.

| ID | Risk | L | I | Mitigation / proof |
|---|---|---|---|---|
| R-01 | Cast devices need a reachable hostname with a publicly trusted certificate; self-signed or private CA setups are expected to fail. Devices may also ignore local DNS. | H | H | Q-01/Q-02; public DNS record pointing to the LAN address, DNS-01 certificate. PoC first. |
| R-02 | MKV is not in Cast's supported container list, so an MKV library casts through remux, not Direct Play. | H | M | Make remux solid; test what each device really plays. |
| R-03 | The Default Media Receiver loses progress reporting when the sender disconnects. | H | M | PoC custom receiver (ADR-08). |
| R-04 | The web Cast sender does not work on iOS browsers (including Chrome) or in browsers without Cast support. | H | M | Document; a native sender is out of scope. |
| R-05 | HLS remux seeking: keyframe-aligned segments, restart on far seek, subtitle and progress timestamp offsets. | H | H | PoC with long MKV files; keep one source-timeline offset in the session. |
| R-06 | Browsers generally offer no audio track switching for progressive files. | H | M | Non-default audio uses remux. |
| R-07 | DTS/TrueHD/AC-3 support varies widely. | H | M | Audio-only transcode; per-device capability profile. |
| R-08 | Image subtitles need video burn-in; HDR/Dolby Vision cannot be tone-mapped on this hardware. | H | M | Report as unsupported with reason; prefer text subtitles. |
| R-09 | Software video transcoding may not reach real time on the target CPU; 4K is not realistic. | H | M | Off by default, CPU warning when switched on, one conversion at a time; the benchmark (P9) is still open. |
| R-10 | Extracting embedded subtitles reads the whole file and can be slow. | M | M | Background extraction and cache; measure. |
| R-11 | PHP and system defaults of a native host (`disable_functions`, `open_basedir`, permissions, missing extensions) differ from the image. | L | M | Production is Docker only since 2026-12-09, so the image fixes them; `pms:doctor` still checks them. |
| R-12 | Misrecognition by GuessIt/TMDB. | H | M | Confidence threshold, review queue, locked manual matches, fixture tests. |
| R-13 | A disconnected disk is read as mass deletion. | M | H | LIB-05/06 guards. |
| R-14 | Grant tokens leak through logs or shared URLs. | M | M | Short lifetime, revocation, log redaction. |
| R-15 | TMDB six-month cache limit conflicts with long offline operation. | M | M | Scheduled refresh well before expiry; purge when expired. |
| R-16 | Remux and transcode caches fill the disk or wear an SSD. | M | M | Size cap, read-rate throttle, eager cleanup. |
| R-17 | Development on Windows/Docker differs from Linux production (case sensitivity, bind-mount speed, LAN access for Cast). | M | M | Test in the Linux containers; test Cast against a Linux host. |
| R-19 | Sources forbid automated access or AI processing, or block it. | H | M | Per-source confirmation, access policy, no circumvention. |
| R-21 | AI-generated rules extract plausible but wrong data, or self-healing loops and spends money. | M | M | Validation, approval, cool-down, hard budgets. |
| R-23 | Downloading content without permission. | M | H | Off by default, recorded authorization, no discovery of sources, restricted URL origins. |

## 8. Cross-cutting

- **Configuration:** `.env` for secrets and environment; database settings for what administrators change.
- **Logging:** CI4 logger; no secrets, PINs or tokens.
- **Errors:** external failures degrade a feature, never the catalog.
- **i18n:** `lang()` for all strings, including those passed to JavaScript; UTC storage, localized display.
- **Testing:** PHPUnit through CI4; SQLite files for database tests (one per parallel run); fixtures for GuessIt and TMDB; tiny generated media samples for FFmpeg integration tests.
- **Native and TV apps:** consume `/api/v1`; token authentication added 2026-12-10 (ADR-20). The apps are not part of this project; catalog and artwork endpoints ([API](API.md#catalog-api)) and library and administration endpoints ([API](API.md#administration-api-apiv1admin-admin)) for them were added 2026-12-11.
