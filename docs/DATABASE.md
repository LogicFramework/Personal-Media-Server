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

Account tables (`users`, `auth_identities`, `auth_logins`, `auth_groups_users`, and so on) and `settings` come from Shield and `codeigniter4/settings` migrations. Roles: `admin`, `member`.

**profiles**

| Column | Type | Notes |
|---|---|---|
| user_id | FK users | cascade |
| name | text | unique per user |
| avatar | text | built-in key or uploaded file name |
| pin_hash | text null | password hash, never the PIN |
| pin_failed_attempts | smallint | default 0 |
| pin_locked_until | timestamptz null | |
| locale | text | default `en` |
| preferred_audio_lang, preferred_subtitle_lang | text null | ISO 639 |
| subtitle_mode | text | `off`, `forced`, `always` |
| view_mode | text | `grid`, `list` |
| autoplay_next | boolean | default true |

## Library

**libraries**: `name` (unique), `kind` (`movies`, `shows`), `enabled`, `scan_interval_minutes` null, `last_scanned_at`.

**library_folders**: `library_id` (cascade), `root_key` (allow-listed media root), `relative_path`. Unique (`root_key`, `relative_path`). Nested or overlapping folders are rejected.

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

**subtitles**: `media_file_id` (cascade), `source` (`embedded`, `external`), `stream_index` null, `relative_path` null, `format`, `is_text`, `language` null, `is_forced`, `is_sdh`, `cache_status` (`none`, `pending`, `ready`, `failed`), `cache_name` null.

**scan_runs**: `library_id` (cascade), `kind` (`full`, `incremental`), `status`, `started_at`, `finished_at`, `files_seen`, `files_added`, `files_changed`, `files_missing`, `errors`, `message`.

## Catalog and metadata

**titles**

| Column | Type | Notes |
|---|---|---|
| kind | text | `movie`, `show`, `season`, `episode` |
| parent_id | FK titles null | season → show, episode → season; cascade |
| library_id | FK libraries null | set on movies and shows |
| name, sort_name, search_name, original_name | text | `search_name` is unaccented and lowercased |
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

Constraints: `CHECK` for parent and numbering per kind; unique (`parent_id`, `season_number`) for seasons; unique (`parent_id`, `episode_number`) for episodes; unique (`library_id`, `kind`, `tmdb_id`) for movies and shows. Indexes: GIN trigram on `search_name`; (`kind`, `sort_name`); (`kind`, `added_at`); `parent_id`.

**title_files**: `title_id` (cascade), `media_file_id` (cascade), `part_number` default 1, `version_label` null. Primary key (`title_id`, `media_file_id`). Supports multi-episode files, multi-part movies and multiple versions.

**genres** (`tmdb_id`, `name`), **title_genres**.

**people** (`tmdb_id` unique, `name`, `fetched_at`), **credits** (`title_id`, `person_id`, `role` = `actor`/`director`/`writer`, `character_name`, `position`).

**images**: `title_id` null, `person_id` null (exactly one set), `kind` (`poster`, `backdrop`, `still`, `portrait`), `source` (`tmdb`, `manual`), `remote_path` null, `local_name`, `width`, `height`, `fetched_at`.

## Activity

**playback_progress**: primary key (`profile_id`, `title_id`); `media_file_id` null (set null), `position_ms`, `duration_ms`, `state` (`partial`, `watched`), `play_count`, `last_played_at`. No row means unwatched. Applies to movies and episodes only; season and show state is derived. Index (`profile_id`, `last_played_at desc`).

**watch_history**: `profile_id`, `title_id`, `started_at`, `ended_at`, `completed`, `target` (`browser`, `cast`).

**favorites**, **watchlist_items**: primary key (`profile_id`, `title_id`), `created_at`. Movies and shows.

All activity rows cascade from the profile. Titles with activity are not deleted automatically (LIB-06).

## Playback

**playback_sessions**

| Column | Type | Notes |
|---|---|---|
| id | uuid | public session id |
| token_hash | bytea unique | SHA-256 of the grant token |
| user_id, profile_id | FK | cascade |
| title_id, media_file_id | FK | cascade |
| target | text | `browser`, `cast` |
| mode | text | `direct`, `remux`, `audio_transcode`, `video_transcode` |
| audio_stream_index, subtitle_id | null | |
| start_offset_ms | bigint | source time of the current HLS run |
| status | text | `created`, `starting`, `active`, `stopped`, `failed`, `expired` |
| process_id | int null | owned by the supervisor |
| last_seen_at, expires_at, revoked_at | timestamptz | |
| error | text null | |

## Jobs and audit

**jobs**: `type`, `payload` jsonb, `status` (`queued`, `running`, `done`, `failed`, `cancelled`), `priority`, `attempts`, `max_attempts`, `available_at`, `reserved_at`, `heartbeat_at`, `progress`, `dedupe_key` null (partial unique index while queued or running), `error`. Stale `running` jobs are re-queued. Finished jobs are pruned.

**audit_events**: `user_id` null, `profile_id` null, `event`, `ip`, `context` jsonb, `created_at`. Pruned after 90 days.

Sessions use CI4's database handler (`ci_sessions`).

## Open points

- Multilingual metadata would add a `title_translations` table; not created until needed.
- If content restrictions (PRO-04) are accepted, add `profile_libraries` and a rating ceiling on `profiles`.
