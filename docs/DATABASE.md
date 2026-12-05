# Database

PostgreSQL 18 (proposed). Schema changes only through CodeIgniter migrations, kept in the owning module.

## Conventions

- `snake_case`, plural table names, `id bigint generated always as identity` unless noted.
- `created_at`, `updated_at` as `timestamptz` (UTC) on mutable tables.
- Durations and positions in integer milliseconds; sizes in bytes (`bigint`).
- Enumerations as `text` with `CHECK` constraints.
- Foreign keys always declared, with explicit `ON DELETE` behavior.
- Extensions: `pg_trgm`, `unaccent` (the migration user needs permission to create them).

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

**profiles**

| Column | Type | Notes |
|---|---|---|
| user_id | FK users | cascade |
| name | text | 1–30 characters; unique per user, ignoring case |
| avatar | text | built-in key; uploaded file names later |
| pin_hash | text null | password hash, never the PIN |
| pin_failed_attempts | smallint | default 0 |
| pin_lockouts | smallint | default 0; consecutive lockouts, doubles the next one |
| pin_locked_until | timestamptz null | |
| locale | text | default `en` |
| preferred_audio_lang, preferred_subtitle_lang | text null | ISO 639 |
| subtitle_mode | text | `off`, `forced`, `always` |
| view_mode | text | `grid`, `list` |
| autoplay_next | boolean | default true |

## Library

**libraries**: `owner_user_id` (FK users, restrict; null for a server library), `shared_all` (default false), `name` (unique per owner, ignoring case), `kind` (`movies`, `shows`), `enabled`, `scan_interval_minutes` null (at least 5), `last_scanned_at`. An account with libraries cannot be removed until they are dealt with.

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

**subtitles**: `media_file_id` (cascade), `source` (`embedded`, `external`), `stream_index` null (embedded), `relative_path` null (external; below the library folder, like `media_files`), `format` (codec of an embedded stream), `is_text` null when the codec is unknown, `language` null, `is_forced`, `is_sdh`, `cache_status` (`none`, `pending`, `ready`, `failed`), `cache_name` null.

**scan_runs**: `library_id` (cascade), `kind` (`full`, `incremental`), `status` (`running`, `completed`, `incomplete` when part of the library could not be examined, `failed`, `cancelled`), `started_at`, `finished_at`, `files_seen`, `files_added`, `files_changed`, `files_moved`, `files_missing`, `errors`, `message`.

Scan rules (`modules/Library`):

- A file is unchanged when path, size and modification time (whole seconds) match. An incremental scan does not read it again unless probing or recognition is unfinished (`probed_at` or `parsed` null). External subtitles are listed for every present file.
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
| season_number, episode_number | int null | |
| year | smallint null | |
| release_date | date null | |
| runtime_ms | bigint null | |
| overview | text null | |
| rating | numeric(3,1) null | |
| content_rating | text null | |
| tmdb_id | int null | |
| match_locked | boolean | protects manual matches |
| locked_fields | jsonb | manually edited fields |
| metadata_fetched_at | timestamptz null | drives the six-month refresh |
| added_at | timestamptz | |

Created so far: everything up to `year`, `match_locked` and `added_at`; `original_name`, the other metadata columns, the TMDB constraint, the trigram index and the remaining tables below arrive with `Metadata` and search.

Constraints: `CHECK` for parent and numbering per kind; unique (`parent_id`, `season_number`) for seasons; unique (`parent_id`, `episode_number`) for episodes; unique (`library_id`, `kind`, `tmdb_id`) for movies and shows. Indexes: GIN trigram on `search_name`; (`kind`, `sort_name`); (`kind`, `added_at`); `parent_id`.

**title_files**: `title_id` (cascade), `media_file_id` (cascade), `part_number` default 1, `version_label` null. Primary key (`title_id`, `media_file_id`). Supports multi-episode files, multi-part movies and multiple versions.

#### Catalog linking rules

- Only files with `match_status` `pending` and a stored `parsed` are linked; all other links survive every scan, full ones included.
- `matched`: linked from the name (`match_confidence` 1). `review`: the season was assumed to be 1 (linked, confidence 0.5), or the name is not recognized (nothing linked, earlier links kept, no confidence). `manual` and `ignored` are never changed. The state is about the link between file and title, not about TMDB.
- A movie is found by library, reduced name and year. A show too, except that a file without a year joins the only show of that name, and the first year seen is given to a show that had none.
- A multi-episode file is linked to each of its episodes. `part_number` comes from the part or disc marker; `version_label` from edition and screen size.
- A renamed file is read again. If it was the only file of its movie and no movie has the new name and year, the title is renamed and keeps its id; otherwise the link moves to the other movie or episode.
- When a file leaves titles without any file for other ones, the catalog announces it inside the same transaction, so that activity [follows](#activity-follows-moved-files).
- Linking never deletes titles. A title without files (after a purge or a rename) is not shown and takes files back under the same name; it goes with its library.

**genres** (`tmdb_id`, `name`), **title_genres**.

**people** (`tmdb_id` unique, `name`, `fetched_at`), **credits** (`title_id`, `person_id`, `role` = `actor`/`director`/`writer`, `character_name`, `position`).

**images**: `title_id` null, `person_id` null (exactly one set), `kind` (`poster`, `backdrop`, `still`, `portrait`), `source` (`tmdb`, `manual`), `remote_path` null, `local_name`, `width`, `height`, `fetched_at`.

## Activity

**playback_progress**: primary key (`profile_id`, `title_id`); `media_file_id` null (set null; the file last played, or the next part to play), `position_ms`, `duration_ms` null, `state` (`partial`, `watched`), `play_count`, `last_played_at`, `created_at`, `updated_at`. No row means unwatched. Applies to movies and episodes only; season and show state is derived. Index (`profile_id`, `last_played_at desc`).

**watch_history**: `profile_id`, `title_id`, `started_at`, `ended_at`, `completed`, `target` (`browser`, `cast`). One row per viewing: a report continues the latest row of the title and target if that ended at most 30 minutes earlier, unless it was completed and the report is not.

**favorites**, **watchlist_items** (not created yet): primary key (`profile_id`, `title_id`), `created_at`. Movies and shows.

All activity rows cascade from the profile and from the title. Titles are deleted only with their library, never by a scan or a purge, so a missing or purged file leaves activity untouched (LIB-05, LIB-06).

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
| dedupe_key | text null | partial unique index while `queued` or `running`, across queues |
| error | text null | last failure, at most 2000 characters |
| created_at, updated_at | timestamptz | |

A failed run is retried after 30 s, doubling up to 1 h, until `max_attempts`. A `running` job without a heartbeat for 300 s is re-queued, or failed when no attempt is left. `jobs:schedule` prunes `done` and `cancelled` jobs after 7 days and `failed` ones after 30, keeping the last job of each schedule entry.

**health_reports**: the last health check recorded by the worker for the admin Health page; at most one row: `results` jsonb (status, and name and detail as language key and values, secrets removed), `checked_at`.

**settings** (from `codeigniter4/settings`) also holds what administrators change: `Config\Pms` playback limits saved on the Settings page, and per account (`context` `user:<id>`) the moment its sessions were revoked.

**audit_events**: `user_id` null, `profile_id` null, `event`, `ip`, `context` jsonb, `created_at`. Pruned after 90 days.

Sessions use CI4's database handler (`ci_sessions`).

Backups contain every table, but no rows of `ci_sessions` and `playback_sessions` ([DEPLOYMENT](DEPLOYMENT.md#backups)). A new table holding revocable credentials must be added to that exclusion. Restore replaces objects in schema `public` only.

## External sources (optional module, not implemented)

Created only by the `Sources` module's migrations. Design: [EXTERNAL-SOURCES](EXTERNAL-SOURCES.md).

| Table | Main columns and constraints |
|---|---|
| `external_sources` | `name`, `base_url`, `allowed_hosts` jsonb, `download_hosts` jsonb, `enabled`, `method`, `method_config` jsonb, `scan_interval_minutes` (≥ 60), `next_scan_at`, `status` (`ok`, `degraded`, `blocked`, `needs_attention`), `terms_confirmed_by`, `terms_confirmed_at`, `ai_allowed` default false, `download_authorized` default false, `authorization_basis`, `authorized_by`, `authorized_at`, `credentials_encrypted` null |
| `extraction_rule_sets` | `source_id`, `page_type`, `version`, `schema_version`, `rules` jsonb, `origin` (`ai`, `manual`), `status` (`candidate`, `active`, `degraded`, `retired`, `rejected`), `validation_report` jsonb, `structure_fingerprint`, `ai_request_id` null, `approved_by`, `activated_at`. Unique (`source_id`, `page_type`, `version`); one active per source and page type (partial unique index) |
| `page_samples` | `source_id`, `page_type`, `url`, `content_reduced`, `fetched_at`; few per source, for validation |
| `source_scan_runs` | `source_id`, `rule_set_id` null, `status`, counts, `requests`, `message`, timestamps |
| `external_items` | `source_id`, `kind` (`movie`, `show`, `season`, `episode`), `external_key`, `name`, `season_number`, `episode_number`, `published_at`, `canonical_url`, `enclosure_url` null, `series_id` null, `match_status`, `first_seen_at`, `last_seen_at`. Unique (`source_id`, `external_key`) |
| `tracked_series` | `title_id` null (library show), `name`, `tmdb_id` null |
| `tracked_episodes` | `series_id`, `season_number`, `episode_number`, `air_date`, `published_at`, `title_id` null. Unique (`series_id`, `season_number`, `episode_number`). Status is derived, not stored |
| `series_follows` | primary key (`profile_id`, `series_id`), `include_specials`, `created_at`; cascades from profile |
| `ai_providers` | `kind`, `label`, `base_url`, `model`, `api_key_encrypted` null, `enabled`, `input_price`, `output_price` (per million tokens), `currency` |
| `ai_requests` | `provider_id`, `source_id`, `purpose`, `status`, `input_tokens`, `output_tokens`, `estimated_cost`, `error`, `created_at`. No prompts or keys |
| `download_tasks` | `source_id`, `external_item_id`, `url`, `status`, `requires_approval`, `approved_by`, `size_bytes`, `sha256`, `destination_path`, `error`, timestamps |

AI limits live in `settings`. Watch state is read from `playback_progress`; nothing is duplicated.

## Open points

- Multilingual metadata would add a `title_translations` table; not created until needed.
- If content restrictions (PRO-04) are accepted, add `profile_libraries` and a rating ceiling on `profiles`.
