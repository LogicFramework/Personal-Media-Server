# Brief for an AI building a client app: Android, LG webOS, Samsung Tizen

You are building a client for **Personal Media Server (PMS)**: a self-hosted movie and TV server. This document tells you what the server is, how its API works, and what a client on each platform must do. It was written on 2026-12-22 against server commit `afa30e9` (version 0.4.1 plus fixes).

## 0. How to use this document

- **Sources of truth, strongest first:**
  1. the running server;
  2. [`openapi.yaml`](openapi.yaml), which describes every `/api/v1` operation (OpenAPI 3.1, written as JSON);
  3. [`contracts/mobile-v2/`](contracts/mobile-v2/), which holds the sign-in schemas and examples; a server test checks them against real responses;
  4. [`mobile-contract-v2.md`](mobile-contract-v2.md) and [`API.md`](API.md);
  5. this brief.

  When they disagree, believe the stronger source and report the difference. §11 lists the differences known today.
- **Do not invent endpoints, fields or codes.** If you need something the API does not offer, say so and stop; do not work around it with web pages or scraping.
- **Mark assumptions.** Anything about a device's codecs, HLS behaviour or player APIs that you have not tested on the device is an assumption. Mark it **(validate)** in code comments and docs.
- **The server repository is not yours to change.** A client never needs a server change to work; if it seems to, report it.

## 1. The product in brief

- **What it is.** One household runs one server, in Docker, on its own hardware. The server scans folders of movies and shows, matches them against TMDB (posters, descriptions, cast) and streams them.
- **Playback.** Direct Play comes first: the original file is sent as it is when the client can play it. Otherwise the file is remuxed into HLS, or only its audio is converted. Video transcoding is off by default and is often unavailable.
- **Who uses it.** Admission is by invitation only. The administrator invites people by email or link. **Members sign in with a six-digit email code; they have no password.** Administrators may use a password or a code.
- **One person, one identity.** Each account has exactly one identity (display name, avatar, language, playback preferences, progress, history, favorites, watchlist). There are **no profiles and no PIN**: nothing to create, pick or switch.
- **Access.** Grants decide what a member sees (all libraries, some libraries, single titles or collections), plus an optional age limit. Anything outside them simply does not exist for that account: lists leave it out and its addresses answer `404`.
- **Many servers.** A person may use several servers. Each is independent: store credentials **per server origin** and never send one server's credential to another.
- **Language.** The UI of the web is English and Romanian. Server texts (error `detail`, TMDB texts) follow the identity's language.
- **Existing clients.**
  - The web UI, served by the server.
  - An Android app in progress: [Personal-Media-Android](https://github.com/LogicFramework/Personal-Media-Android).
  - LG and Samsung apps do not exist yet.
- **License.** The server is MIT. Choose a compatible license for the app, check the license of every library you add, and list them in the app.

## 2. Concepts you will meet

| Concept | Meaning |
|---|---|
| **Server origin** | Scheme, host and port the user typed, for example `https://media.example.com`. All relative URLs the API returns (`/stream/…`, `/artwork/…`) are resolved against it |
| **`instance_id`** | Random, stable id of one installation, from `GET /api/v1/server`. Not secret and not proof of anything. If an origin starts answering with another id, ask the user before continuing |
| **Device** | One installed app on one device. It holds its own credential and can be listed and removed by the user (`GET/DELETE /api/v1/devices`, `GET /api/v1/sessions`) |
| **Scope** | `full`: an app on a phone may do everything the account may. `view`: any television, and anything signed in with a pairing code, may **only watch**. The server decides the scope from the platform and the sign-in method |
| **Platform** | Declared by the app: `android`, `ios`, `google_tv`, `webos`, `tizen`. `google_tv`, `webos` and `tizen` always get `view` |
| **Title** | A movie, show, season or episode, with an `id`. Details, children and state are fetched by title id |
| **Media file** | A playable file of a title, with an `id` (`media_file_id`). Playback is always started for a file, never for a title |
| **Playback session** | Created by `POST /api/v1/playback`. It carries a **grant token** inside its URLs (`/stream/{token}/…`). Players fetch those URLs with no header and no cookie |
| **Source time** | Position in the original file, in milliseconds. Everything the server stores and every progress report uses source time, never the time inside an HLS playlist |

## 3. API conventions

- **Format.** Base path `/api/v1`, HTTPS, JSON, `snake_case`, ISO 8601 UTC timestamps (`2026-12-13T10:00:00Z`), durations in **milliseconds**.
- **Authentication.** `Authorization: Bearer <token>` on every `/api/v1` request except the anonymous ones (server info, sign-in, pairing, refresh).
  - With a token present, the request is judged by the token alone: cookies are ignored and no CSRF token is needed.
  - A bad, ended or empty token is `401 unauthenticated`.
- **Errors** are `application/problem+json`: `{ "type", "title", "status", "code", "detail", "errors": {} }`.
  - Branch on **`code`**, which is stable. Show `detail`, which is translated.
  - `errors` holds messages by field name for `422 validation_failed`.
  - Some problems carry extra members, for example `attempts_left`, `challenge_token` or `limit`.
- **Hidden objects.** An object the account may not see is `404 not_found`, never `403`. `403 forbidden` means the action is not allowed, for example a `view` device calling a route outside its scope.
- **Rate limits.** `429 too_many_attempts` comes with `Retry-After` in seconds. Honour it.
- **Pagination.** `?page=1&per_page=50`, with `per_page` at most 200. Responses look like `{ "data": [...], "meta": { "page", "per_page", "total" } }`. A page past the end is empty.
- **Request bodies.** A JSON body must be an object, and requests that send one need `Content-Type: application/json`.
- **Unknown addresses.** An unknown `/api/` address, or a method an address does not take, is `404 not_found`. An uncaught server error is `500 server_error` (no details, ever).
- **CORS**, which matters for webOS and Tizen web apps:
  - every `/api/…` and `/artwork/…` answer, errors included, carries `Access-Control-Allow-Origin: *` without credentials;
  - a preflight allows only the headers `Authorization`, `Content-Type` and `Accept-Language`, and the methods `GET, POST, PUT, PATCH, DELETE, OPTIONS`;
  - scripts may read `Retry-After`;
  - `/stream/…` sends its own CORS headers.
- **Language.** Anonymous requests follow `Accept-Language` (`en`, `ro`). Signed-in requests follow the identity's `locale`.

## 4. Connecting to a server

1. **Address.** The user types an address. Normalise it to an origin; prefer `https://`. Allow `http://` only for local addresses in debug builds.
2. **`GET /api/v1/server`** is anonymous. It answers:

   ```json
   {
     "product": "pms", "api": 1, "contract_revision": 2, "api_revisions": [1, 2],
     "capabilities": ["email_code_login", "invitations", "refresh_credentials", "native_authorization", "tv_pairing", "effective_permissions", "sessions", "two_factor"],
     "instance_id": "d3b07384-…", "server_name": "Living room",
     "login": { "member": ["email_code"], "admin": ["password", "email_code"], "code_length": 6, "code_ttl_seconds": 900, "resend_after_seconds": 60 },
     "captcha": null,
     "mail_configured": true
   }
   ```

3. **Check the answer:**
   - `product` must be `"pms"`.
   - **`contract_revision` must be at least 2.** If it is missing, show "this server is too old" and stop. Never fall back to asking members for a password.
   - Check `capabilities` before using a feature: `tv_pairing` for TVs, `native_authorization` for Android, `two_factor` for administrator two-factor sign-in.
   - `captcha` is `null` or `{ "provider", "required", "site_key" }`. When `required` is true, direct code and password sign-in from the app is refused with `400 captcha_required`. Android then uses the browser-assisted flow (§5.1); TVs use pairing anyway.
   - `mail_configured: false` means nobody can receive a code. Say so plainly.
4. **Store** the origin, `server_name` and `instance_id`.

## 5. Signing in

### 5.1 Android (phone or tablet): scope `full`

**Default and recommended: browser-assisted sign-in.** It works on every server, with or without CAPTCHA, and the user's email code or password is typed only on the server's own page.

1. **Prepare.** Make a random `code_verifier` (43 to 128 characters), its `code_challenge` (base64url of its SHA-256, no padding) and a random `state` of at least 16 characters.
2. **Start.** Send `POST /api/v1/auth/native/start` with:

   ```json
   { "name": "Pixel 8", "platform": "android", "state": "…", "code_challenge": "…", "code_challenge_method": "S256" }
   ```

   The answer is `201 { "device_code", "authorization_url", "expires_in": 600, "interval": 5, "state" }`.
3. **Open** `authorization_url` in the **external browser** or a Custom Tab, never in a WebView. The person signs in there and approves "Connect Pixel 8".
4. **Poll** `POST /api/v1/auth/native/token` with `{ "device_code", "code_verifier" }`, no faster than `interval` seconds:

   | Answer | Meaning |
   |---|---|
   | `202 { "status": "authorization_pending" }` | Keep waiting |
   | `200 { "state", "credentials": {…} }` | **Check `state` equals yours**, then store the credentials. This answer is given once |
   | `400 pkce_mismatch` | The attempt is over; start again |
   | `403 access_denied` | The person refused |
   | `410 expired` | The 10 minutes passed; start again |
   | `429` | Wait `Retry-After` seconds |

**Direct sign-in in the app, only when `captcha` is `null`.**

- **Member or administrator, by email code:**
  1. `POST /api/v1/auth/code/start` with `{ "email", "purpose": "login", "client": { "kind": "app", "name": "Pixel 8", "platform": "android" } }`. The answer is always `202 { "transaction_id", "code_length": 6, "expires_in": 900, "resend_after": 60, "attempts_left": 5 }`, whether or not the address has an account, so do not suggest one way or the other.
  2. `POST /api/v1/auth/code/verify` with `{ "transaction_id", "code" }`. The code is a **string**: keep leading zeros (`"004217"`).
  3. To resend, wait 60 s and call `POST /api/v1/auth/code/resend` with `{ "transaction_id" }`.
- **Accepting an invitation.** The person opened a link like `/invite/{token}`.
  1. Show what it shares with `GET /api/v1/invitations/{token}`.
  2. Then `code/start` with `"purpose": "invitation", "invitation_token": "<token>"`. The field is `invitation_token`, not `invitation`.
  3. The first successful verify accepts the invitation and signs in.
- **Administrator by password:** `POST /api/v1/auth/password` with `{ "username", "password", "client": { "kind": "app", … } }`. A member gets `403 password_not_allowed`.
- **Two-factor sign-in.** An administrator with two-factor sign-in on gets `401 two_factor_required` with `challenge_token`, `expires_in: 300` and `methods` from password or code sign-in.
  1. Ask for the six-digit authenticator code, or a recovery code.
  2. Send `POST /api/v1/auth/two-factor` with `{ "challenge_token", "code" }`.
  3. Keep the challenge token in memory only.

**Credentials** (from verify, password, two-factor or the native flow):

```json
{ "account": { "id", "email", "username", "role", "membership": { "state", "access_expires_at" } },
  "identity": { "display_name", "avatar", "locale", "preferred_audio_lang", "preferred_subtitle_lang", "subtitle_mode", "view_mode", "autoplay_next" },
  "device": { "id": 3, "name": "Pixel 8", "platform": "android", "scope": "full" },
  "access_token": "…", "access_expires_in": 3600, "refresh_token": "…" }
```

**Renewal on Android:**

- **Lifetimes.** The access token lives **1 hour**. The refresh token rotates on every use and has no fixed end, but a device unused for 90 days is closed.
- **Refresh.** `POST /api/v1/auth/refresh` with `{ "refresh_token" }` returns a new `access_token` and a new `refresh_token`. The old refresh token is dead from then on.
- **One refresh at a time.** Serialise refreshes: run one at a time, and let other requests wait for it.
  - Reusing an already rotated refresh token within 30 s gives `409 refresh_conflict`. Keep the newest pair and retry after `Retry-After: 1`.
  - Reusing it **after 30 s** counts as theft: the device is revoked and the answer is `401 refresh_reuse_detected`.
- **Other refresh answers.** `401 invalid_refresh_token`, `403 account_suspended` and `403 access_expired` mean sign in again.
- **Storage.** Keep tokens in encrypted storage (Android Keystore). Never put them in logs, URLs or crash reports.

### 5.2 LG webOS and Samsung Tizen (televisions): scope `view`

Televisions sign in with a **pairing code** that a person approves in a browser where they are already signed in. Nobody types an email or password on the TV.

1. **Start.** Send `POST /api/v1/devices/pair` with `{ "name": "Living room TV", "platform": "webos" }` (or `"tizen"`). The answer is `201 { "device_code", "user_code", "verification_url", "expires_in": 600, "interval": 5 }`.
2. **Show** `user_code` large, as `XXXX-XXXX`, together with `verification_url` (the server's `/pair` page).
   - Also show a QR code of `verification_url + "?code=" + user_code`, which opens the question directly.
   - `device_code` is the TV's secret: never show it.
3. **Poll** `POST /api/v1/devices/pair/token` with `{ "device_code" }`, no faster than every `interval` seconds:

   | Answer | Meaning |
   |---|---|
   | `202 { "status": "authorization_pending" }` | Keep waiting |
   | `200 { "token", "device": { "id", "name", "platform", "scope": "view" }, "account": { "id", "username", "role" } }` | Approved. Store `token`; it is given once |
   | `403 access_denied` | Refused, or the approving account was disabled meanwhile |
   | `410 expired` | Older than 10 minutes, used or unknown: offer a new code |
   | `429 too_many_attempts` | Wait `Retry-After` seconds |

**The TV token:**

- **Sending it.** Send it as `Authorization: Bearer <token>`.
- **Lifetime.** It has **no refresh token and no hourly expiry**. It keeps working while it is used, and ends after **90 days without use**.
- **It also ends** when the user removes the device, the account signs out everywhere, or the membership ends. Any `401` means: clear the token and show pairing again.
- **Storage.** Keep it in the platform's app storage, never in a URL.
- **Limits.**
  - A member may have a `max_devices` limit, so approval can fail on the browser side with `device_limit_reached`.
  - The server allows 10 new codes per address per 10 minutes and 1000 codes waiting in total, so do not create a new code on every screen refresh.

**Sign-out:** `POST /api/v1/auth/logout` (`204`) ends the current credential. To remove the TV itself, use `DELETE /api/v1/devices/{id}` with its own device id; a `view` device may remove only itself.

## 6. Account and identity

- **`GET /api/v1/me`** gives the account, membership and identity. Use `identity.locale` for the UI language, and the preferences for track choice (§9.4) and autoplay.
- **`PATCH /api/v1/me`** updates identity fields. Allowed for `full` devices; **refused for TVs today** (§11).
- **`GET /api/v1/me/permissions`** gives effective access and limits:

  ```json
  { "access": { "all": false, "libraries": [3], "titles": [], "collections": [], "sources": [ … ] },
    "limits": { "max_streams": 2, "max_devices": 5, "max_height": 1080, "transcoding": false, "download": false, "max_age": 12, "unrated": false },
    "membership": { "state": "active", "access_expires_at": null } }
  ```

  Use it to explain refusals, not to hide content: the server already filters everything. It is **not available to `view` devices**.
- **Sessions and devices.**
  - `GET /api/v1/sessions` lists them; `DELETE /api/v1/sessions/{id}` ends one; `POST /api/v1/sessions/revoke-others` ends all others.
  - These are for `full` devices only. A TV may read `GET /api/v1/devices` and remove itself.

## 7. Catalog

Everything is already filtered to what the account may see. Image fields are **signed relative URLs** (`/artwork/…`) or `null`.

| Call | What you get |
|---|---|
| `GET /api/v1/home` | `{ "featured": { "title": card, "media_file_id", "backdrop", "overview" } \| null, "continue": [card], "recent": [card] }`, at most 20 per row |
| `GET /api/v1/titles?kind=movie\|show` | Cards, paginated. Filters: `q`, `state` (`unwatched`, `partial`, `watched`), `library`, `year`, `genre`, `language`, `resolution`, `audio_lang`, `sub_lang`, `sort` (`name`, `year`, `added`, `rating`, `played`), `reverse=1`. **`kind` is required** |
| `GET /api/v1/genres?kind=…`, `GET /api/v1/years?kind=…` | Choices for the filters |
| `GET /api/v1/libraries` | Visible libraries: `id`, `name`, `kind`, `enabled` |
| `GET /api/v1/titles/{id}` | Details of a movie, show, season or episode (below) |
| `GET /api/v1/titles/{id}/children` | The seasons of a show (specials last), or the episodes of a season; paginated |
| `GET /api/v1/search?q=` | `{ "collections", "movies", "shows", "episodes", "people" }`, from 2 characters; shorter queries give empty lists |
| `GET /api/v1/collections`, `GET /api/v1/collections/{id}` | Movie collections; one collection has `items` in release order and `next`, the movie to play next |
| `GET /api/v1/people/{id}` | A person: photo, biography, `titles` on this server, `filmography` |

**A card** has these fields:

- `id`, `kind`, `name`, `year`, `poster`;
- `state`, `percent`, `position_ms`, `duration_ms`, `remaining_episodes`;
- `resolution`, `media_file_id`, `season_number`, `episode_number`, `show_id`.

`media_file_id` is set in `continue` and in collections, and `null` in `titles` and search. To play from a grid, open the details first. Take progress from `percent`: `duration_ms` may be `null`.

**Details:**

- **Movie.** `id`, `name`, `original_name`, `year`, `overview`, `rating`, `content_rating`, `min_age`, `duration_ms`, `poster`, `backdrop`, `logo`, `genres`, `cast` (with `id` for `/people/{id}`), `directors`, `tagline`, `trailer_url`, `collection`, `enabled`, `state`, `favorite`, `watchlist` and `files`.
- **Show.** The same without the file fields, plus `up_next`: `{ title, media_file_id, position_ms, kind: resume|next|start|again }`. That is the "Play" button of a show.
- **Season.** `season_number`, `show` and `state`.
- **Episode.** `name`, `season_number`, `episode_number`, `show`, `overview`, `still`, `duration_ms`, `state` and `files`.
- **`enabled: false`** means a disabled library: show the title, offer nothing to play.
- **A file** is:
  - `id`, `name` (never a path), `status`, `duration_ms`, `part`, `version`;
  - `video` with `codec`, `width`, `height`, `hdr_format`;
  - `audio[]` with `index`, `codec`, `channels`, `language`, `label`, `default`;
  - `subtitles[]` with `id`, `language`, `forced`, `sdh`, `format`.

  Audio `index` and subtitle `id` are what playback takes.

**Pictures (`/artwork/{signed}`):**

- Load them as they are, resolved against the origin, with **no header**. This works in `<img>` on TVs and with any Android image loader.
- An address is valid for 24 to 48 hours and is the same all day (UTC), so caching works. After that it answers `404`: fetch the API again for fresh addresses.
- Do not try to build artwork URLs yourself.

## 8. Activity

| Call | Notes |
|---|---|
| `GET /api/v1/continue-watching` | Entries `title`, `kind` (`resume`, `next`), `position_ms`, `duration_ms`, `media_file_id`, `last_activity_at`; one per show |
| `GET /api/v1/titles/{id}/state` | For a movie or episode: `state`, `position_ms` (where to resume), `media_file_id` (`null` = nothing playable now), `play_count`. For a season or show: counts |
| `GET /api/v1/titles/{id}/next?media_file_id=` | `{ "data": { "title", "media_file_id", "position_ms", "duration_ms" } \| null, "autoplay": bool }`: the episode to offer after this one |
| `PUT` / `DELETE /api/v1/titles/{id}/watched` | Mark watched or unwatched (cascades for show and season); `204` |
| `PUT` / `DELETE /api/v1/titles/{id}/favorite`, `…/watchlist` | Movies and shows only; `204` |
| `DELETE /api/v1/titles/{id}/continue` | Take off *Continue watching*; `204` |
| `GET /api/v1/history`, `/favorites`, `/watchlist` | Paginated lists |
| `GET /api/v1/lists`, `GET /api/v1/lists/{id}` | The person's lists and lists shared with them. Creating and editing lists is for `full` devices |
| `GET /api/v1/notifications`, `POST /api/v1/notifications/read` | The bell: new movies and episodes |

## 9. Playback

### 9.1 The flow

1. **Choose the file and the start position:**
   - for a movie or episode, `GET /api/v1/titles/{id}/state` gives `media_file_id` and `position_ms`;
   - for a show, take `up_next` from its details;
   - from *Continue watching*, the entry carries both.
2. **Create a session:** `POST /api/v1/playback`.

   ```json
   {
     "media_file_id": 77,
     "start_ms": 754000,
     "audio_stream_index": null,
     "subtitle_id": null,
     "capabilities": {
       "containers": ["mp4", "mkv", "webm"],
       "video": ["h264:high:5.1", "hevc:main10:5.1"],
       "audio": ["aac", "ac3", "eac3", "opus", "mp3", "flac"],
       "max_height": 2160,
       "max_audio_channels": 6,
       "hdr": false,
       "audio_track_switching": true
     }
   }
   ```

   - Omit `target`; the default is `browser`, which means "this client" (`cast` is for Google Cast only).
   - The answer is `201`:

   ```json
   {
     "id": "uuid", "mode": "direct" | "remux" | "audio_transcode" | "video_transcode",
     "reasons": ["container_unsupported"],
     "url": "/stream/{token}/file" | "/stream/{token}/hls/index.m3u8",
     "content_type": "video/x-matroska" | "application/vnd.apple.mpegurl",
     "start_offset_ms": 754000, "duration_ms": 5400000,
     "audio_tracks": [{ "index": 1, "codec": "aac", "channels": 2, "language": "en", "label": null, "default": true, "selected": true }],
     "subtitles": [{ "id": 3, "language": "en", "forced": false, "sdh": false, "format": "srt", "url": "/stream/{token}/subtitles/3.vtt", "styled_url": null, "burn_in": false, "selected": false }],
     "markers": { "intro": { "start_ms": 62000, "end_ms": 141000 }, "credits": null },
     "thumbnails": { "urls": ["/stream/{token}/thumbnails/sheet-001.jpg"], "interval_ms": 10000, "width": 160, "height": 90, "columns": 10, "rows": 10, "count": 60 },
     "expires_at": "2026-12-04T22:00:00Z"
   }
   ```

3. **Play `url`**, resolved against the origin, with **no Authorization header**: the token is in the path.
   - `mode: "direct"`: the original file over HTTP byte ranges. Seek in the player itself, and start by seeking to `start_ms`.
   - Any other mode: HLS with fMP4 segments, details in §9.3.
   - The token in these URLs is a secret. Do not log it, and do not keep it after the session ends.
4. **Report progress** with `POST /stream/{token}/progress`. The body is `{ "position_ms": <source time>, "state": "playing" | "paused" | "ended" }`; no header is needed.
   - **When:** every 10 s while playing, once on pause, once after a seek, and with `"state": "ended"` at the end of the file.
   - **On close**, send the last report with `"release": true`. That stores the position and ends the session in one request, so do not also call `DELETE`.
   - Use `DELETE /api/v1/playback/{id}` only to drop a session in which nothing was played.
   - A `paused` report does not keep the stream alive; a stream idle for 90 s is stopped. When resuming after a long pause, check the session (`GET /api/v1/playback/{id}`) and create a new one if it is gone (`404`).
5. **At the end of an episode**, call `GET /api/v1/titles/{id}/next?media_file_id=<file just played>`. If `data` is not null and `autoplay` is true, offer the next episode with a short countdown, then repeat from step 2.

### 9.2 Declaring capabilities

The server decides the mode from what you declare. Declare honestly, and per device; never copy a list from another platform.

- **`containers`.** Accepted names: `mp4`, `mkv`, `webm`, `mpegts`, `mp3`, `ogg`, `wav` (aliases `matroska`, `ts`, `mp2t`, `m4v`). MKV support decides whether most files can Direct Play.
- **`video`.** Entries are `codec[:profile[:max level]]`: `h264`, `hevc` (or `h265`), `vp9`, `av1`.
  - With no profile, the codec covers H.264 up to High, HEVC Main, VP9 Profile 0 and AV1 Main.
  - `h264:high` also covers Main; `hevc:main10` also covers Main.
  - A level limit is not met by a stream whose level is unknown.
  - 10-bit H.264 counts as unsupported unless declared.
- **`audio`.** Codec names: `aac`, `ac3`, `eac3` (alias `ec3`), `opus`, `mp3`, `flac`, `vorbis`, `dts`, `truehd`. Declare `ac3`, `eac3`, `dts` and `truehd` only if the device decodes them or passes them through to the receiver.
- **`max_height`** is the screen or decoder limit. **`max_audio_channels`** defaults to 2: declare 6 for 5.1 output.
- **`hdr: true`** only if the device and screen play HDR10 or HLG. There is no tone mapping: HDR video never goes to an SDR client, so the file becomes unplayable instead.
- **`audio_track_switching: true`** only if the player can switch tracks inside a progressive file. Otherwise choosing a non-default track makes the server remux.
- **Detecting what a device supports:**
  - **Android.** Use `MediaCodecList` and Media3 or ExoPlayer's renderer capabilities.
  - **webOS and Tizen.** The platform documents list the supported codecs per TV model year **(validate on each TV)**. In the web view, `HTMLMediaElement.canPlayType()` and `MediaSource.isTypeSupported()` give hints. Test real files.

**If playback cannot start**, the answer is `422` with a `code`:

- Not playable for this device: `video_transcode_disabled`, `audio_transcode_disabled`, `hdr_unsupported`, `hdr_transcode_unsupported`, `video_transcode_4k_unsupported`, `transcode_target_unsupported`, `image_subtitle_unsupported`, `video_stream_missing`. Show `detail`.
- The file: `file_missing`, `file_not_ready`.
- Limits: `stream_limit_reached` (also `409`, see §11) and `transcode_limit_reached`.
- Member limits: `403 quality_not_allowed`, `403 transcoding_not_allowed`.
- `404` means the file is not visible: refresh the screen.

`reasons` in a successful answer explain why Direct Play was not chosen. Use them for a small "why" line in a diagnostics screen.

### 9.3 HLS specifics

- **Segments** are fMP4 of about 6 s. The playlist type is `EVENT`: it **grows while FFmpeg works** and becomes complete at the end. Right after the start it may hold a single segment.
- **`503` with `Retry-After`** on a segment or subtitle means "starting, try again". The player must retry, not fail.
- **Seeking:**
  - Inside the produced range, seek locally.
  - Beyond it, call `POST /api/v1/playback/{id}/seek` with `{ "position_ms": <source time> }`. The server restarts FFmpeg at the keyframe before that position; reload the same `url`.
  - Then read `GET /api/v1/playback/{id}`. The new run begins at **`actual_offset_ms`**, which is `null` until it has started.
- **Converting times.** Source time = `actual_offset_ms + playlist time − first video timestamp of the run`. That timestamp is about 0.08 to 0.13 s; read it from the player if it is exposed, otherwise treat it as 0 and accept a small error **(validate)**.
- **Before the first seek** the run starts at `start_ms`, rounded down to a keyframe, so convert positions the same way.
- **Native HLS players** may treat a growing `EVENT` playlist as live with no seek bar (seen in Chromium). On webOS and Tizen, test the TV's own `<video>` player against hls.js, which the web player uses **(validate)**. On Android, Media3 HLS is expected to handle `EVENT` playlists **(validate)**.
- **Audio track or burned-in subtitle changes** need a **new session** with `audio_stream_index` or `subtitle_id`, started at the current position. Close the old one with a `release` report.

### 9.4 Tracks, subtitles, markers, thumbnails

- **Audio.** The file's default track plays unless you pass `audio_stream_index`. Applying the person's `preferred_audio_lang` is **your job**: pick the first `audio[]` entry with that language.
- **Subtitles**, from the session's `subtitles` list:
  - `url` is WebVTT in source time. `null` means an image subtitle, or text that cannot be converted.
  - `styled_url` is the ASS/SSA script, only for a client that renders ASS itself (optional).
  - `burn_in: true`: an image subtitle can be drawn into the video only by a new session with that `subtitle_id`, and only when the server has video transcoding on.
  - `503` with `Retry-After` while a worker converts a subtitle.
  - `subtitle_mode` is `off`, `forced` (only forced subtitles in `preferred_subtitle_lang`) or `always` (a subtitle in `preferred_subtitle_lang` whenever there is one). Choose the matching subtitle yourself.
  - **During HLS after a seek**, cues are in source time while the playlist starts at `actual_offset_ms`, so shift them yourself.
- **Subtitles from the internet** (optional; `view` devices are allowed):
  1. `POST /api/v1/files/{id}/subtitle-search` with `{ "language": "ro" }`, then poll `GET …/subtitle-search?language=ro`.
  2. `POST /api/v1/files/{id}/subtitle-downloads` with `{ "result": "<id>" }`, then poll `GET /api/v1/subtitle-downloads/{id}`.
  3. When it is `ready`, play `/stream/{token}/subtitles/{subtitle.id}.vtt` in the open session.

  The result texts come from outside the server: show them as plain text.
- **Markers.** `markers.intro` and `markers.credits`, in source time, or `null`. While the position is inside one, offer *Skip intro* or *Skip credits*, which seeks to `end_ms`. Always `null` for movies.
- **Thumbnails** for the seek bar, or `null` until the server made them. Frame `n` (0 to `count − 1`) shows position `n × interval_ms`:
  - it is on sheet `floor(n / (columns × rows))`;
  - at column `n mod columns` and row `floor((n mod (columns × rows)) / columns)`;
  - each frame is `width` × `height` pixels.

## 10. What a TV (`view`) may call

Anything else is `403 forbidden`. The list is the server's `Modules\Identity\Filters\ViewScope`:

| Method | Paths after `/api/v1/` |
|---|---|
| GET | `me`; `devices`; `continue-watching`, `history`, `favorites`, `watchlist`; `libraries`, `titles`, `genres`, `years`; `home`, `search`, `collections`, `collections/{id}`; `people/{id}`; `lists`, `lists/{id}`; `titles/{id}`, `titles/{id}/children`, `titles/{id}/state`, `titles/{id}/next`; `playback/{id}`; `files/{id}/subtitle-search`; `subtitle-downloads/{id}`; `notifications` |
| POST | `auth/logout`; `notifications/read`; `playback`; `playback/{id}/seek`; `files/{id}/subtitle-search`, `files/{id}/subtitle-downloads` |
| PUT | `titles/{id}/watched`, `…/favorite`, `…/watchlist` |
| DELETE | `devices/{id}` (itself only); `titles/{id}/watched`, `…/favorite`, `…/watchlist`, `…/continue`; `playback/{id}` |

`/stream/…` and `/artwork/…` need no API token, so they work on TVs too. Watch parties and the phone remote (`/api/v1/parties`, `/api/v1/remote/…`) are **not** available to TVs.

## 11. Known differences and gaps (as of 2026-12-22)

These were found in an API review. Code against the behaviour described here, and keep it easy to change.

| Topic | What the server really does | What to do |
|---|---|---|
| `PATCH /api/v1/me` from a TV | Refused with `403 forbidden`, although API.md says a TV may save its audio and subtitle preferences | On TVs, keep preferences locally; read them from `GET /me` |
| `stream_limit_reached` | `409` when the member's own limit is hit, `422` when the server's slots are full | Handle the code with either status |
| `download_not_allowed`, `limits.download` | Never enforced; there is no download feature | Do not build downloads or offline playback |
| Refresh reuse in openapi.yaml | openapi says `refresh_token_reused`; the server sends **`refresh_reuse_detected`** | Use `refresh_reuse_detected` |
| `X-PMS-Contract` header | Only `GET /api/v1/server` checks it, and the CORS preflight does not allow it | **Do not send it.** Check `contract_revision` in the body instead |
| Password confirmation for administrators | Off by default on servers, so admin actions do not ask for it | Not relevant to viewing apps. If an admin screen gets `403 password_confirmation_required`, call `POST /api/v1/auth/confirm` with the password |
| A library's file search total | May count titles above an age limit | Not used by viewing apps |
| Versioning policy | Additive changes stay in `/api/v1`; breaking changes are promised a new revision, but there is no deprecation process yet | Tolerate unknown fields and unknown enum values; never fail on an extra key |

## 12. Platform notes

### Android (phone and tablet)

- **Stack.** Kotlin, Media3 ExoPlayer (Direct Play with ranges and HLS fMP4 work there), OkHttp or Ktor. Store tokens with the Android Keystore.
- **Base URL.** Make it configurable per server: an app holds several servers and switches between them.
- **Debug setup.** The emulator reaches a server on the host at `http://10.0.2.2:<port>`. Allow cleartext for debug builds only.
- **Sign-in.** The native flow (§5.1) by default. Android App Links back into the app are optional: they only open the app and never carry a credential, and polling works without them.
- **Google TV** (platform `google_tv`) would get `view`. Phones may also cast with Google Cast (`target: "cast"`); that is optional and needs the server's casting setting, see [STREAMING §9](STREAMING.md#9-google-cast).

### LG webOS and Samsung Tizen (web apps on the TV)

- **Packaging.** Packaged web apps (HTML, CSS, JS), so their origin is not the server's: every API call is cross-origin.
  - Use `fetch` with `Authorization: Bearer …` and `Content-Type: application/json` only. Those headers are allowed by the preflight; anything else fails it.
  - Never rely on cookies.
- **Media.** `<img src>` for `/artwork/…` and `<video src>` (or hls.js on an `<video>`) for `/stream/…` work without headers, because the credential is in the path.
- **Remote control.** Navigation is by the TV remote: design for focus and D-pad (arrows, OK, Back), with visible focus and large targets.
  - Handle the platform Back key: on webOS, `keyCode` 461. On Tizen, register keys with `tizen.tvinputdevice` **(validate both per platform version)**.
- **Pairing screen.** Show the code large, plus a QR code. Keep polling while visible; stop and offer a new code after `410`.
- **Playback.**
  - Prefer Direct Play: declare the TV's real containers and codecs; many TVs play MKV with HEVC and AC-3/E-AC-3 **(validate per model)**.
  - For HLS, check whether the built-in player handles a growing `EVENT` playlist and fMP4, or bundle hls.js where MSE is available **(validate)**.
- **Text.** Show text from the server (names, overviews, subtitle search results) as text, never as HTML.
- **Storage.** `localStorage` or the platform's storage for the origin and the TV token, one entry per server.

## 13. Test server and fixtures

- **Isolated local servers.** Follow [`contracts/mobile-v2/integration-setup.md`](contracts/mobile-v2/integration-setup.md) and [mobile-contract-v2 §10](mobile-contract-v2.md#10-android-integration-setup-isolated). In short:
  1. Start two servers with Docker on ports 7891 and 7892.
  2. Point their mail at a local SMTP capture (Mailpit on `127.0.0.1:1025`).
  3. Create an administrator with `php spark pms:user:create`, then invite a member from the web.
  4. The member's email codes arrive in the capture.
- **Without CAPTCHA keys**, `captcha` is `null` and direct code sign-in works.
- **Fixtures.** Sign-in responses are in `docs/contracts/mobile-v2/examples/*.json` (index in `index.json`), and their schemas in `schemas/`. Use them in unit tests of the client.
- **Media.** Use files you are allowed to use, such as Blender Studio films (CC BY), in several containers (MP4, MKV) and codecs (H.264, HEVC, AAC, AC-3) to see Direct Play, remux and audio transcode happen. See [`TEST-MEDIA.md`](TEST-MEDIA.md).

## 14. Definition of done for a client

- [ ] Adds a server by address, checks `product` and `contract_revision ≥ 2`, stores `instance_id` and warns when it changes.
- [ ] Signs in the platform's way: the native flow on Android (and code or password when `captcha` is null), pairing on TVs. Handles `two_factor_required` on Android.
- [ ] Keeps credentials per server; on Android serialises refreshes and handles `409 refresh_conflict` and `401 refresh_reuse_detected`; on any `401` asks to sign in again.
- [ ] Browses home, movies, shows (with filters), seasons, episodes, search, collections and people, with signed pictures.
- [ ] Plays with honest capabilities. Direct Play seeks locally. HLS handles `503 Retry-After`, a growing playlist, remote seek and `actual_offset_ms`.
- [ ] Reports progress in source time (every 10 s, on pause and seek, `ended`, `release: true` on close) and resumes where the person stopped, on every device.
- [ ] Picks audio and subtitles from the identity's preferences; shows WebVTT subtitles; offers *Skip intro*, *Skip credits* and the next episode.
- [ ] Shows the server's `detail` for every refusal; never shows a stack trace, token or URL with a token.
- [ ] Never logs tokens, codes, the TV's `device_code` or `/stream/` URLs.
- [ ] UI text in English and Romanian, through the platform's resource system.
