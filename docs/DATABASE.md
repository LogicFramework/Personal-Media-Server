# Database

SQLite (ADR-18), the only database. Schema changes only through CodeIgniter migrations, kept in the owning module. The definitions in this document are written in the PostgreSQL notation the schema was designed in; the table below maps them to what SQLite stores.

## Conventions

- `snake_case`, plural table names, `id bigint generated always as identity` unless noted.
- `created_at`, `updated_at` as `timestamptz` (UTC) on mutable tables.
- Durations and positions in integer milliseconds; sizes in bytes (`bigint`).
- Enumerations as `text` with `CHECK` constraints.
- Foreign keys always declared, with explicit `ON DELETE` behavior.
- No extensions: folding and typo search are SQLite functions registered by the driver (`pms_fold`, `pms_word_similar`).

### SQLite schema (ADR-18)

Every module keeps its tables in `modules/<Module>/Database/Sqlite/schema.sql`, the final state of its migrations, and installs them with `App\Database\SqliteBaseline`. The mapping from the PostgreSQL definitions used in this document:

| PostgreSQL | SQLite |
|---|---|
| `bigint GENERATED ALWAYS AS IDENTITY` | `INTEGER PRIMARY KEY AUTOINCREMENT` |
| `timestamptz`, `date` | `TEXT`, UTC, `YYYY-MM-DD HH:MM:SS`; default `CURRENT_TIMESTAMP` |
| `boolean` | `INTEGER CHECK (x IN (0, 1))` |
| `jsonb` | `TEXT CHECK (json_valid(x))` |
| `inet`, `uuid`, `varchar` | `TEXT` |
| `x = ANY (ARRAY[...])`, `num_nonnulls` | `x IN (...)`, a sum of `IS NOT NULL` |
| `pg_trgm` and `unaccent` indexes | no index: the functions `pms_fold` and `pms_word_similar` filter the names (T10.4) |
| `ci_sessions.data bytea` | `TEXT` |

Column names, nullability, foreign keys, checks and indexes are the same as in the PostgreSQL schema; a script compared both after the conversion.

## Relationships

```mermaid
erDiagram
  users ||--o{ profiles : owns
  users ||--o{ libraries : owns
  users ||--o{ library_shares : receives
  users ||--o{ account_folders : "may use"
  libraries ||--o{ library_shares : "shared by"
  libraries ||--o{ library_folders : has
  library_folders ||--o{ media_files : contains
  media_files ||--o{ media_streams : has
  media_files ||--o{ subtitles : has
  titles ||--o{ titles : parent_of
  titles ||--o{ title_files : "played by"
  media_files ||--o{ title_files : provides
  titles ||--o{ title_genres : tagged
  genres ||--o{ title_genres : groups
  titles ||--o{ credits : features
  collections ||--o{ titles : groups
  collections ||--o{ images : pictured_by
  people ||--o{ credits : appears_in
  profiles ||--o{ playback_progress : tracks
  profiles ||--o{ watch_history : logs
  profiles ||--o{ favorites : keeps
  profiles ||--o{ watchlist_items : queues
  titles ||--o{ playback_progress : for
  profiles ||--o{ playback_sessions : starts
  media_files ||--o{ playback_sessions : streams
  libraries ||--o{ scan_runs : records
```

## Identity

Account tables (`users`, `auth_identities`, `auth_logins`, `auth_groups_users`, and so on) and `settings` come from Shield and `codeigniter4/settings` migrations. Roles: `admin`, `member`. `users.id` is Shield's `integer`, so foreign keys to it are `integer` too. Accounts have no e-mail address; Shield's password identity holds the placeholder `<username>@pms.invalid`.

The `Identity` module also owns `ci_sessions` and `audit_events`; other modules record events through its `auditLog` service.

**devices**: apps and televisions holding an access token. The token is a row of Shield's `auth_identities` (hash only); `last_used_at` there is the device's last use. Both tables here keep moments as integer epoch seconds, and are created by their own migrations, not by `schema.sql`.

| Column | Type | Notes |
|---|---|---|
| user_id | FK users | cascade |
| identity_id | FK auth_identities | cascade; unique |
| name | text | 1–60 characters |
| platform | text | `android`, `ios`, `google_tv`, `webos`, `tizen` |
| scope | text | `view`, `full` |
| state | json | what a browser keeps in its session: selected profile with PIN mark and last use, password confirmation |
| created_at | integer | a device created at or before the account's revocation moment (`settings`) is over |

Removing or signing out a device deletes both rows. Rows of devices ended otherwise (password change, disabled account, 90 days unused) stay, are not listed and are not pruned yet.

**device_pairings**: codes waiting for approval. `device_code_hash`, `user_code_hash` (SHA-256, each unique), `name`, `platform`, `status` (`pending`, `approved`, `denied`), `user_id` (FK users, cascade) and `decided_at` (both set unless pending), `expires_at`. A row is deleted when its token is collected; expired rows are deleted at the next new code.

**profiles**: the one identity of an account (unique index `profiles_one_per_account` on `user_id`; contract revision 2 has no second profile and no PIN). The table keeps its name because activity rows reference it.

| Column | Type | Notes |
|---|---|---|
| user_id | FK users | cascade |
| name | text | display name, 1–30 characters |
| avatar | text | built-in key; uploaded file names later |
| locale | text | default `en` |
| preferred_audio_lang, preferred_subtitle_lang | text null | ISO 639 |
| subtitle_mode | text | `off`, `forced`, `always` |
| view_mode | text | `grid`, `list` |
| episode_view | text | `list` (default), `grid`: the episodes of a show page |
| episode_order | text | `desc` (default, newest first), `asc` |
| autoplay_next | boolean | default true |
| night_audio | boolean | default false: the web player evens out loudness (night mode) |

**two_factor_accounts**, **two_factor_recovery_codes**, **two_factor_challenges** (ACC-03, migration `2026-12-21-000003_CreateTwoFactor`, epoch seconds, every `user_id` FK users with cascade):

- `two_factor_accounts`: `user_id` (primary key), `secret` (20 random bytes encrypted with the installation key, base64), `enabled_at` (null while an enrolment waits for its first code; such a row older than 15 minutes is replaced), `last_step` (the last 30-second step whose code was accepted: a code works once), `created_at`.
- `two_factor_recovery_codes`: `user_id`, `code_hash` (HMAC-SHA256 of the account and the code under a key derived from `encryption.key`; unique per account), `used_at`. Ten per account; new ones replace all.
- `two_factor_challenges`: the second step of one sign-in. `token_hash` (keyed hash, unique), `user_id`, `client_kind` (`browser`, `app`, `device`), `client_name`, `client_platform`, `ip`, `attempts` (at most 5), `status` (`open`, `used`, `locked`), `expires_at` (5 minutes), `created_at`. Rows a day past their end are deleted when a new challenge is made.

Turning two-factor sign-in off deletes the account's rows of all three tables.

## Access (contract revision 2)

Tables of `modules/Access` (migrations `2026-12-18-*`; the first refuses to run, before any write, when an account still has more than one profile).

- **account_access**: `user_id` (cascade, primary key), `email` (normalized, unique), `email_verified_at`, `status` (`active`, `suspended`), `suspended_at`, `access_expires_at`, limits `max_streams`, `max_devices`, `max_height`, `allow_transcoding`, `allow_download` (null = no cap; the last two default off), `max_age` (null = no age limit, otherwise 0 to 18) and `allow_unrated` (default on; whether titles without a rating are allowed under `max_age`; both PRO-05, migration `2026-12-21-000005_AddAgeLimits`), `invited_by`, `created_at`. Library's `AccessRepository` reads the age limit, as it reads the grants.
- **invitations**: `kind` (`email`, `link`), `email` null, `token_hash`, `created_by`, `expires_at` null (never), `max_uses` null (unlimited), `used_count`, `grant_expires_at`, `limits` json, `revoked_at`, `sent_at`, `created_at`. **invitation_redemptions**: unique (`invitation_id`, `user_id`) makes accepting idempotent; the use is counted by one conditional update.
- **access_grants**: `user_id`, `invitation_id` null, `scope` (`all`, `library`, `movie`, `series`, `collection`), `scope_id` null for `all`, `label`, `expires_at`, `revoked_at`. Unique per user, scope, id and invitation. Grants merge; nothing is visible without one. The migration turned old `library_shares` into library grants labelled "Earlier share"; ownership and `shared_all` no longer widen access.
- **login_challenges**: `transaction_id_hash`, `purpose` (`login`, `invitation`), `email`, `code_hash` (keyed hash; null for an address that gets no mail), `attempts`, `expires_at`, `resend_at`, `consumed_at`, `invitation_id`, `client` json.
- **web_sessions**: `token_hash`, `user_id`, `created_at`, `expires_at` (six calendar months), `last_seen_at`, `ended_at`. **refresh_tokens**: hashed rotating tokens per device with a rotation family, `used_at`, `replaced_by`. **native_authorizations**: `code_hash`, PKCE `challenge`, `state`, `status`, `user_id`, `expires_at`, `ip`, `created_at`.
- Settings (encrypted where marked): `Access.instanceId`, `Access.mail*` (password sealed), `Access.captcha*` (secret sealed), `Access.mailLastFailure`.

## Library

**libraries**: `owner_user_id` (FK users, restrict; null for a server library), `shared_all` (default false), `name` (unique per owner, ignoring case), `kind` (`mixed`, `movies`, `shows`), `enabled`, `scan_interval_minutes` null (at least 5), `last_scanned_at`. An account with libraries cannot be removed until they are dealt with.

**library_shares**: `library_id`, `user_id` (both cascade; together the primary key). Accounts a library is shared with one by one.

**account_folders**: `user_id` (cascade), `root_key`, `relative_path` (links resolved; `""` is the whole root), unique together. Folders an administrator lets an account build libraries from (LIB-12).

**library_folders**: `library_id` (cascade), `root_key` (allow-listed media root), `relative_path`. Unique (`root_key`, `relative_path`). The path is stored with symbolic links resolved; `""` means the whole root. Nested or overlapping folders are rejected.

**media_files**

| Column | Type | Notes |
|---|---|---|
| library_folder_id | FK | restrict |
| relative_path | text | unique with folder |
| size_bytes | bigint | |
| modified_at | timestamptz | |
| fingerprint | text null | size plus hash of head and tail blocks; indexed |
| container | text null | |
| duration_ms, bitrate | bigint null | |
| status | text | `present`, `missing`, `error` |
| missing_since | timestamptz null | |
| probed_at | timestamptz null | |
| parsed | jsonb null | raw GuessIt result |
| match_status | text | `pending`, `matched`, `review`, `manual`, `ignored` |
| match_confidence | real null | |
| last_error | text null | |

**media_streams**: `media_file_id` (cascade), `stream_index`, `kind` (`video`, `audio`, `subtitle`), `codec`, `profile`, `level`, `width`, `height`, `bit_depth`, `frame_rate`, `hdr_format`, `channels`, `language`, `label`, `is_default`, `is_forced`. Unique (`media_file_id`, `stream_index`).

**media_nfo** (REC-08): one row per NFO file a present video uses. `library_folder_id` (cascade), `relative_path` (unique with folder), `size_bytes` and `modified_epoch` (integer seconds) of the file when read, `kind` (`movie`, `tvshow`, `episode`, `link` for a bare IMDb address) or null with `problem` (`too_large`, `dtd`, `not_nfo`), `tmdb_id`, `imdb_id`, `tvdb_id`, `title`, `original_title`, `year`, `plot` (null when absent), `content_rating` (as written in `<mpaa>`, otherwise `<certification>`; movies and shows only; migration `2026-12-22-000001_AddNfoContentRating`, which has the next scan read earlier files once more), `episodes` (JSON `[[season, episode, title], …]` of an episode NFO), `read_at`. Read again only when size or modification time change; a row nobody uses any more is deleted. **media_file_nfo**: `media_file_id` (primary key, cascade), `nfo_id` (the file's own NFO) and `show_nfo_id` (its `tvshow.nfo`), each null or a `media_nfo` row (set null). Both written only by scans; see [ARCHITECTURE](ARCHITECTURE.md#4-key-flows) for which NFO a video uses and what recognition makes of it.

**media_file_checks**: `media_file_id` (PK, cascade), `size_bytes` and `modified_at` of the file when checked, `status` (`ok`, `problem`), `problems` (comma separated: `unreachable`, `no_video`, `no_audio`, `no_duration`, `decode_errors`, `timeout`), `detail` null (up to 1000 characters of FFmpeg errors), `checked_at`. The worker job `file_check`, every 15 minutes, decodes 8 seconds at the start, middle and end of the next 6 present files that were never checked or whose size or modification time changed (`ffmpeg -v error … -f null -`, one thread); more than 3 error lines at one point, a non-zero exit or a 90-second timeout is a problem. FFmpeg only reads the file. Shown in the admin *Library report*.

**audio_fingerprints**: `media_file_id` (PK, cascade), `size_bytes` and `modified_at` of the file when read, `head` and `tail` (base64 of raw Chromaprint values from FFmpeg's `chromaprint` muxer, one every 0.1238 s: the first quarter of the episode up to 10 minutes, and the last 5 minutes), `tail_offset_ms`, `created_at`, `analyzed_at` null until compared. **media_markers**: primary key (`media_file_id` cascade, `kind` `intro` or `credits`), `start_ms`, `end_ms`. The worker job `find_markers`, every 15 minutes, fingerprints 4 present episode files with sound whose season has another present file (again when size or modification time changes), then compares each new one with up to 3 episodes of its season, nearest numbers first: the longest stretch of near-equal values (at most 6 of 32 bits differ, gaps up to 3.5 s) of at least 15 s is the intro (at most 180 s) at the start and the credits at the end. A new fingerprint makes the episodes of its season that lack a marker compare again. Validated with real FFmpeg on generated audio (within about a second); real series **(validate)**.

**media_thumbnails**: `media_file_id` (PK, cascade), `size_bytes` and `modified_at` of the file when made, `status` (`ready`, `failed`), `directory` (below `pms.cachePath`: `thumbnails/{media_file_id}-{12 hex of size and time}`), `interval_ms`, `tile_width`, `tile_height`, `columns`, `rows`, `sheets`, `count`, `detail` (why it failed), `made_at`. The worker job `make_thumbnails`, every 5 minutes behind the scans (priority −10), takes 4 present files with a video stream and a length that have no row or changed since, and runs FFmpeg once per file on its key frames only (`-skip_frame nokey`, `-threads 1`, 30-minute limit): one frame every 10 s, 160 pixels wide with square pixels, 10 × 10 to a JPEG sheet. FFmpeg writes into a `.part-` folder that is renamed into place. A failure is recorded and not tried again until the file changes. Each run first forgets the sheets of files that are no longer present and of rows whose folder is gone (the cache was emptied: they are made again), and deletes folders older than an hour that no row names. Measured in the development container on a generated 1080p H.264 file with a key frame every 2 s: 1.4 s for 10 minutes and one sheet of 116 KB; a two-hour film makes 8 sheets, about 1 MB. A real library is limited by reading the file, since every key frame is read **(validate)** on the network share.

**watch_parties**: `code` (16 hex characters, unique), `host_user_id` (cascade), `media_file_id` (cascade), `playing` (0/1), `position_ms`, `changed_at_ms` (server time of the last change), `changed_by` null, `revision`, `created_at`, `expires_at_ms` (6 hours after the last request). **watch_party_members**: primary key (`party_id` cascade, `user_id` cascade), `name` (the profile's), `seen_at_ms`. No media and no grant: each member plays through their own session (docs/API.md, Watch parties).

**remote_players**: `id` (16 hex characters, primary key), `user_id` (cascade), `media_file_id` (cascade), `state` (JSON of what the player said about itself, checked and cut to size), `seen_at_ms`, `created_at`. **remote_commands**: `id`, `player_id` (cascade), `command`, `value` null, `created_at_ms`; read and deleted by the player's next report, at most 20 per player. A player not heard from for 15 s is not listed; rows older than 6 hours are deleted when a player registers. Its own store rather than a role in a watch party: a party is one shared place every member follows with equal rights, while a remote sends commands one way to one player and needs its tracks, its intro and its next episode, and a phone is not a viewer (docs/API.md, Remote).

**subtitles**: `media_file_id` (cascade), `source` (`embedded`, `external`, `downloaded`), `stream_index` null (embedded), `relative_path` null (external: below the library folder, like `media_files`; downloaded: below the subtitle store, `<2 hex>/<sha-256>.<ext>`), `format` (codec of an embedded stream), `is_text` null when the codec is unknown, `language` null, `is_forced`, `is_sdh`, `cache_status` (`none`, `pending`, `ready`, `failed`), `cache_name` null.

A scan reads and writes `embedded` and `external` rows only; `downloaded` rows stay when the file is rescanned, renamed or moved (they follow the `media_files` id). A changed file resets their `cache_*` columns, like all others.

**subtitle_searches** (module `Subtitles`): one row per (`media_file_id` cascade, `provider`, `language`): `query` jsonb (what was asked), `status` (`pending`, `ready`, `failed`), `error_code`, `results` jsonb (the provider's offers: title, release name, hearing impaired, season, episode, the provider's own reference), `requested_at`, `fetched_at`. A ready search is reused for 12 hours, a failed one for 5 minutes unless a person asks again.

**subtitle_downloads**: `media_file_id` (cascade), `profile_id` (set null), `provider`, `candidate_id`, `language`, `candidate` jsonb, `status` (`queued`, `ready`, `failed`), `error_code`, `subtitle_id` (set null; the `subtitles` row made), `created_at`, `updated_at`. The rows also count what the server asked of the provider in the last hour.

**scan_runs**: `library_id` (cascade), `kind` (`full`, `incremental`), `status` (`running`, `completed`, `incomplete` when part of the library could not be examined, `failed`, `cancelled`), `started_at`, `finished_at`, `files_seen`, `files_added`, `files_changed`, `files_moved`, `files_missing`, `errors`, `message`.

Scan rules (`modules/Library`):

- A file is unchanged when path, size and modification time (whole seconds) match. An incremental scan does not read it again unless probing or recognition is unfinished (`probed_at` or `parsed` null). External subtitles and NFO files are listed for every present file; an NFO file is read only when new or changed, and a video whose NFO appeared, changed or went returns to `pending` unless it is `manual` or `ignored`.
- `library:scan <id> --accept-empty <folder id,...>` confirms that those folders were emptied on purpose; the ids may be left out only when the library has one folder.
- Nothing is deleted by a scan. A file not found becomes `missing`. A folder that cannot be resolved or listed, or that holds no video although entries exist, is left untouched; so are entries below a sub-folder or link that cannot be examined. `library:scan --accept-empty` confirms that a folder was emptied on purpose.
- `fingerprint` is the size plus a SHA-256 of the first and last 64 KiB; empty files have none. A missing file and a new one with the same fingerprint in the same library are one moved file when that is unambiguous (one on each side, or equal file names): the row keeps its id, `parsed` is read again and the row returns to `pending` for the catalog, unless it is `manual` or `ignored`. Moves between libraries are not detected.
- A file FFprobe cannot read gets `status` `error` and `last_error`; it is read again when it changes, in a full scan, or, if it could not even be opened, in the next scan.
- Entries are removed only on request: purging missing files, or removing a folder or library with `--delete-entries`.

## Catalog and metadata

**titles**

| Column | Type | Notes |
|---|---|---|
| kind | text | `movie`, `show`, `season`, `episode` |
| parent_id | FK titles null | season → show, episode → season; cascade |
| library_id | FK libraries null | set on movies and shows; cascade |
| match_key | text null | movies and shows: the recognized name reduced as for `search_name`; unique per library, kind and year; metadata does not change it |
| name, sort_name, search_name, original_name | text | `search_name` is unaccented and lowercased; `name` is empty for seasons and for unnamed episodes |
| recognized_name | text | the name from the file, restored when metadata is discarded |
| recognized_overview | text null | movies and shows: the plot of an NFO file (REC-08), shown while no source gives one and restored when metadata is discarded |
| recognized_rating, recognized_rating_age | text null, smallint null | movies and shows: the content rating of an NFO file and its minimum age (REC-08, PRO-05; migration `2026-12-22-000002_AddRecognizedRating`), shown as `content_rating` and `rating_age` while no source gives one of a known age, and restored when metadata is discarded |
| rating_recognized | integer 0/1, default 0 | movies and shows: whether `content_rating` and `rating_age` are the NFO file's, so that a changed file replaces only its own rating (migration `2026-12-22-120000_AddRatingRecognized`) |
| season_number, episode_number | int null | |
| year | smallint null | |
| release_date | date null | |
| runtime_ms | bigint null | |
| overview | text null | |
| rating | numeric(3,1) null | |
| content_rating | text null | the label as shown (`PG-13`, `FSK 12`), of the country in `metadata.ratingCountry` or else the United States; at most 20 characters |
| rating_age | smallint null | the minimum age the label stands for, 0 to 18 (PRO-05; migration `2026-12-21-000004_AddAgeRatings`, which filled it from the labels already stored); null: unrated. Movies and shows only: episodes count with their show. Locked with `content_rating` when set by hand |
| tmdb_id | int null | |
| collection_id | FK collections null | movies only; set null when the collection goes. Cleared with everything else TMDB said about the title |
| collection_checked | boolean | false for movies matched before collections existed: the next lookup fetches such a movie again, once, to learn its collection |
| match_locked | boolean | protects manual matches |
| locked_fields | jsonb | manually edited fields |
| metadata_status | text | `pending`, `matched`, `review`, `none`, `failed` (movies and shows; seasons and episodes become `matched` once looked up) |
| metadata_attempted_at | timestamptz null | orders the waiting titles; a `failed` one waits 24 hours |
| metadata_fetched_at | timestamptz null | drives the six-month refresh; null on a season or episode not looked up yet |
| added_at | timestamptz | |

Created so far: all columns above. Search folds names with `public.pms_fold(text)`, an immutable SQL function for `unaccent(lower(…))`, and has GIN trigram indexes on `pms_fold(search_name)` and `pms_fold(original_name)`. A part of a name matches; from four characters on also a name whose `word_similarity` to the text is at least 0.4, which forgives typos (threshold chosen on the test examples, untuned **(validate)** against a real library).

Index on (`library_id`, `kind`).

Constraints: `CHECK` for parent and numbering per kind; unique (`parent_id`, `season_number`) for seasons; unique (`parent_id`, `episode_number`) for episodes; unique (`library_id`, `kind`, `tmdb_id`) for movies and shows. Indexes: GIN trigram on `search_name`; (`kind`, `sort_name`); (`kind`, `added_at`); `parent_id`.

**title_files**: `title_id` (cascade), `media_file_id` (cascade), `part_number` default 1, `version_label` null. Primary key (`title_id`, `media_file_id`). Supports multi-episode files, multi-part movies and multiple versions.

#### Catalog linking rules

- Only files with `match_status` `pending` and a stored `parsed` are linked; all other links survive every scan, full ones included.
- `matched`: linked from the name (`match_confidence` 1). `review`: the season was assumed to be 1 (linked, confidence 0.5), or the name is not recognized (nothing linked, earlier links kept, no confidence). `manual` and `ignored` are never changed. The state is about the link between file and title, not about TMDB.
- What the NFO files of a file say (REC-08) replaces what GuessIt read before linking: the title and year of a movie NFO or of the show's `tvshow.nfo`, and the season and episodes of an episode NFO. A movie or show gets the NFO's plot as `recognized_overview`, shown as `overview` while no source gave one and not written by a person.
- A movie is found by library, reduced name and year. A show too, except that a file without a year joins the only show of that name, and the first year seen is given to a show that had none.
- A multi-episode file is linked to each of its episodes. `part_number` comes from the part or disc marker; `version_label` from edition and screen size.
- A renamed file is read again. If it was the only file of its movie and no movie has the new name and year, the title is renamed and keeps its id; otherwise the link moves to the other movie or episode.
- When a file leaves titles without any file for other ones, the catalog announces it inside the same transaction, so that activity [follows](#activity-follows-moved-files).
- Linking never deletes titles. A title without files (after a purge or a rename) is not shown and takes files back under the same name; it goes with its library.

#### Metadata rules

- Metadata changes `name`, `sort_name`, `search_name` and the descriptive columns, never `match_key`, `year`, `recognized_name`, `recognized_overview`, `recognized_rating` or file links, and never a field listed in `locked_fields`.
- A title with `match_locked` is not searched for; if it has a `tmdb_id`, that record is fetched.
- When the linker renames a movie, or gives a show its first year, an unlocked title forgets its metadata, its seasons and episodes included, and is `pending` again. Pictures are shown only for `matched` titles.
- A season or episode TMDB does not know is marked as looked up and not asked about again until a refresh.
- Refresh (MET-04): matched titles, their seasons and episodes and their pictures older than 150 days are fetched again; unmatched search results of that age are searched anew. A refresh that fails keeps the old data and is tried again a day later. A record TMDB no longer has takes its data with it.
- Expiry: at 175 days (at most 180) everything from TMDB is deleted: title columns (names return to those from the files), search results, genres, people, credits and pictures. Identity, links to files, locked fields and records a person chose stay, and the title is looked up again later.

#### Manual corrections (REC-06, REC-07)

- Assigning a file sets `match_status` `manual`, ignoring it `ignored` (and unlinks it); scans and linking never change either, also after a move. "Recognize again" makes it `pending`.
- Choosing a record sets `tmdb_id` and `match_locked`; "no record" sets `match_locked` without one, and the title is neither looked up nor listed for review. Both also make the title's files `manual`, so a later rename keeps them there. What was stored from TMDB before is deleted.
- A typed name or description is listed in `locked_fields`; neither metadata, expiry nor a renamed file replaces it.
- Merging moves the files of one movie or show to another of the same library and makes them `manual`. The empty title stays, hidden; a new file under its old name would join it again.
- "Withdraw all corrections" clears `match_locked` and `locked_fields`; files stay `manual` until recognized again one by one.

**title_matches** (module `Metadata`): `title_id` (primary key, cascade), `status` (`matched`, `needs_review`, `no_candidates`), `reason` null (`title_mismatch`, `year_mismatch`, `low_score`, `ambiguous`, `duplicate`), `confidence` null, `candidates` jsonb (at most 10: `tmdb_id`, names, year, overview, poster path, scores), `fetched_at`. The review queue is the titles in `review` or `none` with these rows.

**collections** (module `Catalog`): `tmdb_id` unique, `name`, `sort_name`, `search_name` (as for titles), `overview` null, `fetched_at` (set whenever a movie of it is fetched), `details_fetched_at` null (when its own record was fetched), `details_attempted_at` null (a failed try waits 24 hours). A collection is a series TMDB says movies belong to (`belongs_to_collection` of a movie, then `GET /collection/{id}` for the description and the list of parts, kept in **collection_parts**: `collection_id` (cascade), `tmdb_id`, `name`, `release_date` null; a collection page names the released parts no library has a present file of). It is not scanned or typed: a row exists while a movie refers to it, and a collection page lists only movies with a file. A movie belongs to at most one.

- A lookup that applies a movie's record sets its collection (creating or renaming the row) in the same transaction, or clears it when TMDB names none. A movie that is left for review or fails to match leaves its collection.
- Whatever discards what TMDB said about a title (a corrected record, "no record", withdrawn corrections, a record TMDB no longer has, expiry) also clears `collection_id`; the next lookup of that title sets the collection of the record it now has. Rows no movie refers to are deleted, with their pictures, by the scheduled tidy-up.
- Expiry (MET-04): a collection fetched longer ago than the expiry age is deleted with its pictures; its movies lose the link and are looked up again.
- Pictures: `images` rows with a `collection_id` instead of a `title_id`; only `poster` and `backdrop`.

**genres** (`tmdb_id` unique, `name`, `fetched_at`), **title_genres**.

**people** (`tmdb_id` unique, `name`, `fetched_at`, `profile_path` null: the photograph TMDB names in the credits; and the person's own record, fetched only when their page is opened: `biographies` null (JSON, text by language), `birthday`, `deathday`, `place_of_birth`, `imdb_id` null, `filmography` null (JSON: every movie and show TMDB credits them in, at most 400, the newest first, each with `kind`, `id` (TMDB's), `name`, `year`, `role`, `character`, `poster` (TMDB's path) and `episodes`; whether one is on this server is worked out when it is read, from `titles.tmdb_id`), `details_fetched_at`, `details_attempted_at`), **credits** (`title_id`, `person_id`, `role` = `actor`/`director`/`writer`, `character_name`, `position`). Movies and shows: directors, writers and the first 30 actors.

**images**: `title_id` (cascade), `collection_id` (cascade) or `person_id` (cascade), exactly one of them, `kind` (`poster`, `backdrop`, `still`, `logo`: the title drawn as a transparent picture; `portrait`: only and always a person's), `source` (`tmdb`, `manual`, `frame`: a frame of the episode's own file, made when there is no other still and replaced by TMDB's; its `remote_path` is not a TMDB path but says which file and version it was taken from, and `local_name` stays null when no frame could be taken), `remote_path` null, `local_name` null until downloaded (below `pms.cachePath`), `width`, `height`, `attempted_at`, `fetched_at`. Unique (`title_id`, `kind`), (`collection_id`, `kind`) and (`person_id`, `kind`). Portraits are downloaded for the 18 leading actors of a movie or show (the ones a page shows) and for a person whose page was opened; everyone else shows an initial.

**title_extras** (`title_id` PK, cascade): what the answer that describes a movie or show also says, at no further request: `tagline`, `status` (TMDB's, lower case with underscores: `returning_series`, `ended`, `canceled`, …), `original_language` (ISO 639-1, indexed: the list filter), `origin_country`, `imdb_id`, `network` (a show's first), `next_air_date`, `trailer_key` (YouTube id of the official trailer), `fetched_at`. **title_recommendations** (`title_id`, `tmdb_id`, `position`): up to 20 records TMDB recommends beside it; a page shows those that are titles here. **title_translations** (`title_id`, `locale`, `name`, `overview`, `tagline`, all null when not translated): the texts in the interface languages other than `metadata.language`; for movies and shows from the `translations` of the same answer, for episodes from one more request per season and language. All three are replaced with every lookup and removed with the match.

**tmdb_candidates** (primary key `kind` (`movie`, `show`), `tmdb_id`): what TMDB says of titles the server may not have, kept from answers the server asks for anyway (a title's `recommendations`, a person's `combined_credits`) and, for a title a profile liked or wants, a missing collection part or one that may be suggested to a member with an age limit, from its own record (`fetch_candidate`): `name`, `release_date`, `poster_path`, `overview`, `genre_ids` (JSON list of TMDB genre ids), `rating` (null without votes), `votes`, `original_language`, `imdb_id`, `content_rating` and `rating_country` (PRO-05; own record only; a row never replaces them; no rating with a `full_fetched_at` means TMDB has none, without one that nobody asked), `fetched_at`, `full_fetched_at`, `attempted_at` (a failed try waits 6 hours). Adult and softcore rows are never kept. **candidate_recommendations** (`kind`, `source_tmdb_id`, `tmdb_id`, `position`; cascades from its candidate): the recommendations of a looked-up candidate. Both are deleted after the expiry age like every TMDB datum (MET-04); a candidate whose own record is that old but which a list named since keeps only what the list said. `titles.recommendations_checked` is 0 for movies and shows matched before the rows were kept, which the next metadata run looks up once more; `people.filmography_version` below 2 counts as no filmography, and the filmography's entries carry `order`, the billing position of a movie's cast credit (a show's credit has `episodes` instead).

**tmdb_change_checks** (`kind` PK = `movie`/`show`, `checked_on`): the day up to which TMDB's change list was read (see ARCHITECTURE, Metadata). Actor search uses a GIN trigram index on `public.pms_fold(people.name)`.

## Activity

**playback_progress**: primary key (`profile_id`, `title_id`); `media_file_id` null (set null; the file last played, or the next part to play), `position_ms`, `duration_ms` null, `state` (`partial`, `watched`), `play_count`, `last_played_at`, `created_at`, `updated_at`. No row means unwatched. Applies to movies and episodes only; season and show state is derived. Index (`profile_id`, `last_played_at desc`).

`playback_progress.continue_hidden` (0/1): left out of *Continue watching* until played again.

**title_requests**: `user_id` (FK users, cascade), `text` (up to 200 characters), `status` (`open`, `done`, `declined`), `created_at`, `updated_at`. What members ask the administrator to add; at most ten open per account.

**notifications** (the header bell, docs/UI-UX.md): `kind` (`movie`, `episode`, `update`), `title_id` (FK titles, cascade; unique; set for movies and episodes), `version` (unique; set only for `update`: the release tag or the revision), `created_at` (for a title, its `added_at`). One row per event for the whole server, not per account: who hears of a title is decided when the list is read, by what the account may see then (`Catalog::visibleIds`); updates are listed for administrators only. Rows are added after a library's files were linked (`catalog_titles_linked`): every movie and episode of that library added in the last 30 days and not announced yet, so a missed announcement is caught by the next. The update check adds one row per newer version it finds. Rows older than 90 days are deleted then. Only the last 30 days are listed and counted.

**notification_marks**: `user_id` (PK, FK users, cascade), `read_through`: every notification with an id up to it is read (*Mark all as read*). **notification_reads**: primary key (`user_id`, `notification_id`), both cascade: single notifications read after the mark.

**expected_shows**: `show_id` (PK, FK titles, cascade), `checked_at`, `next_check_at` (UTC). Which shows TMDB was asked about for their episode lists (ADM-06) and when to ask again: a day later while an episode aired in the last 45 days or the newest season has an undated one, 30 days otherwise.

**expected_episodes**: primary key (`show_id`, `season_number`, `episode_number`), `show_id` FK titles (cascade), `name` (up to 200 characters), `air_date` (`YYYY-MM-DD`, null while TMDB has no date). Every episode TMDB lists for a show, with or without a file; specials (season 0) are not stored. What is missing is worked out when the page is read: an episode with `air_date` up to today and no episode title of the same numbers linked to a `present` file, in a season that has a present file or began in the last 90 days. A forgotten or re-matched show loses its rows with the rest of its TMDB data.

**watch_history**: `profile_id`, `title_id`, `started_at`, `ended_at`, `completed`, `target` (`browser`, `cast`), and what the viewing keeps of its title: `top_id`, `top_kind`, `top_name` (the movie, or the show of an episode) and `season_number`, `episode_number` (episodes). One row per viewing: a report continues the latest row of the title and target if that ended at most 30 minutes earlier, unless it was completed and the report is not. The row cascades from the profile; deleting the title sets `title_id` to null (`ON DELETE SET NULL`), and trigger `titles_keep_history` first writes the names and numbers the title had then. Such rows are left out of a person's history list and of genres and languages, and still count in the statistics under `top_id` (index `watch_history_top`); title ids are never reused.

**custom_lists**: `profile_id` (the owner, cascade), `name` (1 to 100 characters), `created_at`, `updated_at`. **custom_list_items**: primary key (`list_id` cascade, `title_id` cascade), `position`, `added_at`. **custom_list_shares**: primary key (`list_id` cascade, `user_id` cascade): accounts that may read the list. A reader sees and counts only titles their own libraries hold; when titles merge, the place on a list follows like favorites do.

Viewing statistics (`/statistics`, `/admin/statistics`) read `watch_history` only: per viewing `ended_at − started_at`, grouped by the movie or the show (episode → season → show), by month (`substr(ended_at, 1, 7)`, UTC) and by profile; index `watch_history_ended (ended_at, started_at)` serves the server-wide year. Measured 2026-12-19 in the development container on 100 000 viewings spread over three years, all of one profile (the worst case for a person's page): 110–190 ms per query, three queries a page. Viewings of a title deleted from the catalog still count, under the name it had, without a link; so do titles the reader cannot open any more. When titles merge (`TitlesReplaced`), history moves with `HistoryRepository::copy` and `forgetTitle`.

**favorites**, **watchlist_items**: primary key (`profile_id`, `title_id`), `created_at`; both references cascade. Movies and shows. When files move to other titles (`TitlesReplaced`), what is listed follows a movie, and a show once its last file has gone to another show.

**title_marks**: primary key (`profile_id` cascade, `kind` (`movie`, `show`), `tmdb_id`), `mark` (`like`, `dislike`, `hidden`), `created_at`, `updated_at`; a new mark replaces the earlier one. **person_marks**: primary key (`profile_id` cascade, `tmdb_id`), `mark` (`like`, `dislike`), `created_at`, `updated_at`. **wanted_titles**: primary key (`profile_id` cascade, `kind`, `tmdb_id`), `created_at`; index (`kind`, `tmdb_id`). Keyed by TMDB's ids, not by titles: they survive expiry and the deletion of a library (DSC-01, DSC-04).

All activity rows cascade from the profile, and from the title except `watch_history` (above). Titles are deleted only with their library, never by a scan or a purge, so a missing or purged file leaves activity untouched (LIB-05, LIB-06).

### Activity follows moved files

A moved or renamed file keeps its `media_files` id ([scan rules](#library)) and usually its title. When linking it gives it other titles instead (a renumbered episode, a renamed show folder, a name that is another movie's), progress and history of each title it leaves **without any file** move to the titles that took over, in the same transaction, for every profile. As many new titles as left ones pair up in viewing order; otherwise each new one takes over from each left one. Where a profile already has progress on the new title, the later activity wins and play counts add up. A title that keeps another file keeps its activity. Not covered: files renamed onto paths other files just had (seen as changed content, not as moves), and moves between libraries.

### Watch state rules

Implemented without database access in `modules/Activity/Services/Rules`.

- Reports under 60 s are ignored and leave existing progress untouched; reaching 90 % counts even below 60 s. Both thresholds are configurable (`activity.recordAfterSeconds`, `activity.watchedPercent`; the history gap is `activity.historyGapMinutes`).
- A part with a following part of the same version never makes a title watched; at its end the progress points to the start of the next part.
- An episode counts towards its season and show while a file is linked to it, present or not, or while the profile has progress on it.
- With an unknown or zero duration a title is watched only when the player reports `ended`.
- Rewatching past 60 s turns a watched title partial again; `play_count` rises each time it becomes watched.
- A report for a multi-episode file applies to each of its episodes.
- Marking watched skips titles already watched, resets the position, keeps `play_count` and sets `last_played_at`. Clearing deletes the row. A show cascade includes specials and missing episodes.
- A season or show is watched when all its episodes are, unwatched when none has progress, otherwise partial. Specials count towards a show only if it has nothing else.
- Next episode: viewing order across seasons and numbering gaps, skipping missing episodes and the others in the file just played. Specials and regular episodes never lead into each other.
- Continue watching: partial movies and one entry per show, newest activity first, missing files left out. Per show: the latest activity if partial; else the first unwatched or partial episode after the last watched one; else the latest partial left behind.

## Discovery

**suggestions**: primary key (`profile_id` cascade, `kind`, `tmdb_id`), `score` (0 to 1), `parts` (JSON: `S`, `P`, `G`, `Q`, `bonus`), `first_reason` (`collection`, `similar`, `people`, `genres`, `rated`), `reasons` (JSON of TMDB ids: `signals` as `movie:603`, `people`, `genres`, `collection`), `built_at`; index (`profile_id`, `score desc`). Up to 200 movies and 200 shows per profile, replaced by each build. **discovery_builds** (`profile_id` PK cascade, `built_at`, `age_limit`): that a list was built, even an empty one, and with which age limit (`12`, `12+unrated`, empty for none); one of another limit counts as none. **discovery_budget** (`profile_id` PK cascade, `day`, `used`): TMDB lookups a profile's builds queued that day (at most 200). How the score is made: docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md §8.

## Playback

**playback_sessions**

Created by the proof of concept migrations (T1.4, T1.5) and given owners by T6.2. There is no title until the catalog exists. A row with `user_id`, `profile_id`, `media_file_id` and `auth_mark` all null is a command-line trial grant (`poc:grant`); a constraint allows only all or none. A grant is refused after `expires_at` (absolute) or after 4 hours without use since `last_seen_at`.

| Column | Type | Notes |
|---|---|---|
| id | uuid | public session id |
| token_hash | text unique | SHA-256 of the grant token, hexadecimal |
| user_id, profile_id | FK null | cascade |
| media_file_id | FK null | cascade |
| media_root_key, relative_path | text | the file's path when the grant was made; a request is refused if the file has another one now |
| auth_mark | text null | SHA-256 over the password and PIN hashes at creation; a difference revokes |
| target | text | `browser`, `cast` |
| mode | text | `direct`, `remux`, `audio_transcode`, `video_transcode` |
| audio_stream_index | int null | |
| audio_channels | smallint null | most channels of transcoded audio |
| video_height | smallint null | tallest picture of transcoded video: the server's and the client's limit at creation |
| subtitle_id | FK null | chosen at creation; set null with the subtitle |
| generation | int | raised by every seek restart |
| start_offset_ms | bigint | requested position of the current HLS run |
| actual_offset_ms | bigint null | keyframe where that run really begins |
| status | text | `created` (waiting), `active` (FFmpeg running), `complete`, `idle` (restarted on request), `failed`, `stopped` (grant no longer valid) |
| process_id | int null | owned by the supervisor |
| created_at, last_seen_at, expires_at, revoked_at | timestamptz | |
| error | text null | for operators; may quote paths |

Old rows are not pruned yet.

## Jobs and audit

**jobs** (module `Jobs`):

| Column | Type | Notes |
|---|---|---|
| queue | text | default `default`; each worker serves one or more |
| type | text | selects the handler |
| payload | jsonb | key order is not preserved |
| status | text | `queued`, `running`, `done`, `failed`, `cancelled` |
| priority | smallint | higher runs first, then by `available_at` |
| attempts, max_attempts | int | default maximum 3 |
| available_at | timestamptz | delayed start and retry back-off |
| reservation | text null | random per run; every worker write requires it |
| reserved_at, heartbeat_at | timestamptz null | |
| cancel_requested_at | timestamptz null | a running job stops at its next heartbeat |
| progress | smallint | percent |
| note | text null | what a running job is doing (`reading\|340\|1017`), written with the heartbeat, cleared when the job starts; shown to administrators |
| dedupe_key | text null | partial unique index while `queued` or `running`, across queues |
| error | text null | last failure, at most 2000 characters |
| created_at, updated_at | timestamptz | |

A failed run is retried after 30 s, doubling up to 1 h, until `max_attempts`. A handler may postpone itself, which queues it for later without using up an attempt. A `running` job without a heartbeat for 300 s is re-queued, or failed when no attempt is left. `jobs:schedule` prunes `done` and `cancelled` jobs after 7 days and `failed` ones after 30, keeping the last job of each schedule entry.

**notification_targets** (module `Admin`, ADM-09): `id`, `kind` (`ntfy`, `webhook`), `host` (shown on the page), `config` (the address, ntfy topic and token or webhook secret as JSON, encrypted with the installation key and base64-encoded), `events` (JSON list of `titles`, `requests`, `updates`), `last_status` (`sent`, `failed` or null), `last_error` (`HTTP <status>` or `unreachable`, at most 100 characters), `last_at`, `created_at`. At most 10 rows (checked by the service). The settings key `Integrations.announcedThrough` holds the id of the last notification handed to the targets; `Integrations.scanKeyHash` and `Integrations.scanKeyCreatedAt` the HMAC of the scan trigger's key and when it was made (ADM-08).

**watch_imports** (module `Admin`, ADM-10): `id`, `source` (`jellyfin`, `emby`, `plex`), `host` (shown on the page), `secret` (address and key as JSON, encrypted with the installation key and base64-encoded; null once the run ends, fails, is cancelled or `expires_at` passes), `status` (`connecting`, `connected`, `previewing`, `previewed`, `importing`, `done`, `failed`, `cancelled`), `users` (JSON: the source's user ids and names), `mapping` (JSON: source user id → account id), `preview` and `result` (JSON: per user the counts of movies and episodes made watched, positions set, titles kept, under a minute, not visible and not found, and at most 500 titles not found), `error` (`HTTP <status>`, `unreachable`, `invalid answer`, `expired` or similar, at most 100 characters), `created_by` (set null), `created_at`, `updated_at`, `expires_at` (an hour after the last step). Runs older than 90 days are deleted when a new one starts. Imported progress is ordinary `playback_progress`; no `watch_history` row is written.

**health_reports**: the last health check recorded by the worker for the admin Health page; at most one row: `results` jsonb (status, and name and detail as language key and values, secrets removed), `checked_at`.

**settings** (from `codeigniter4/settings`) also holds what administrators change: `Config\Pms` playback limits saved on the Settings page, and per account (`context` `user:<id>`) the moment its sessions were revoked.

**audit_events**: `user_id` null, `profile_id` null, `event`, `ip`, `context` jsonb, `created_at`. Pruned after 90 days.

`audit_events` also records `device.added`, `device.revoked`, `device.pairing_approved` and `device.pairing_denied`.

Sessions use CI4's database handler (`ci_sessions`).

Backups contain every table, but no rows of `ci_sessions`, `playback_sessions`, `devices` and `device_pairings`, and no access tokens of `auth_identities` ([DEPLOYMENT](DEPLOYMENT.md#backups)). A new table holding revocable credentials must be added to that exclusion. Restore replaces objects in schema `public` only.

## Open points

- Multilingual metadata would add a `title_translations` table; not created until needed.
- If content restrictions (PRO-04) are accepted, add `profile_libraries` and a rating ceiling on `profiles`.
