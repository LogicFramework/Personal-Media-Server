# API

Two surfaces: server-rendered pages for the web UI, and a JSON API under `/api/v1` used by the web UI's JavaScript and by apps and televisions ([devices](#devices-and-pairing)). Streaming endpoints live under `/stream`.

[openapi.yaml](openapi.yaml) describes every `/api/v1` operation (OpenAPI 3.1, written as JSON); a test fails while a route is missing from it. A new route is added there together with this document.

## Conventions

- JSON, `snake_case`, ISO 8601 UTC timestamps, durations in milliseconds.
- Authentication: the session cookie (browsers), where unsafe methods require a CSRF token header, or a device token in `Authorization: Bearer <token>` (apps and televisions, [below](#devices-and-pairing)).
- Profile context comes from the server session, or from the device of the token, never from a request parameter. Where this document says *session* about the selected profile or password confirmation, a device has its own.
- Pagination: `?page=1&per_page=50` (max 200). Responses: `{ "data": [...], "meta": { "page", "per_page", "total" } }`.
- Errors use `application/problem+json`: `{ "type", "title", "status", "code", "detail", "errors": {} }`. `code` is stable and translatable.
- A JSON request body is an object. Where a body is read, anything else, a non-empty list included, is `422 validation_failed` with `errors.body`; no body counts as an empty object.
- Objects the caller may not access return `404`.
- Absolute filesystem paths of the server (health details, the cache path) are returned only to administrators. The [library routes](#library-api) also answer accounts that are not: they give paths relative to a media root or to a library folder, as the web pages show them. The message of a library's last scan, shown to who manages it as on the web, can name files and folders.

Access levels: **anon**, **account** (signed in; the level the table calls *profile* below is the same, as every account has its one identity), **admin** (admin role with recent password confirmation for sensitive actions).

## Sessions and identity (contract revision 2)

The full contract, with schemas and sanitized examples, is [mobile-contract-v2.md](mobile-contract-v2.md) and `docs/contracts/mobile-v2/`; `ContractV2Test` keeps them in step with the server. There are no profiles: an account has exactly one identity (display name, avatar, language and playback preferences), and nothing creates, selects, switches or deletes one. No PIN exists. Members are admitted only by an administrator's invitation and always sign in with a six-digit email code; administrators may use a password or a code.

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/server` | anon | Capability marker (`capabilities`, `contract_revision`, `api_revisions`), `instance_id`, `server_name`, login methods, CAPTCHA site key |
| GET | `/api/v1/invitations/{token}` | anon | What an invitation shares; never uses it up |
| POST | `/api/v1/auth/code/start` | anon | Ask for a code (`email`, `purpose` = `login` or `invitation`, with an invitation `invitation_token`; optional `captcha_token`, `client`); always the same `202` for a well-formed address |
| POST | `/api/v1/auth/code/resend` | anon | New code after 60 s; the old one stops working |
| POST | `/api/v1/auth/code/verify` | anon | Check the code; the first success accepts the invitation and signs in |
| POST | `/api/v1/auth/password` | anon | Administrator password sign-in (members get `403 password_not_allowed`) |
| POST | `/api/v1/auth/two-factor` | challenge | Second step of a sign-in answered `401 two_factor_required`: `{ "challenge_token", "code" }` (authenticator or recovery code) gives what the first step would have |
| POST | `/api/v1/auth/refresh` | refresh token | Rotate the app credentials |
| POST | `/api/v1/auth/native/start`, `/token` | anon | Browser-assisted sign-in for native apps (PKCE `S256`, state, approval and polling) |
| POST | `/api/v1/auth/login` | anon | Administrator password sign-in for a browser (cookie session) |
| POST | `/api/v1/auth/logout` | account | Sign out; revokes the grants of that browser or device. A device's token ends |
| POST | `/api/v1/auth/confirm` | account | Re-enter password (administrators; not for `view` devices) |
| GET | `/api/v1/me` | account | Account, membership state and identity |
| PATCH | `/api/v1/me` | account | Update the identity |
| GET | `/api/v1/me/permissions` | account | Effective access with its sources, and the limits |
| GET | `/api/v1/sessions` | account | Browser sessions and devices of the account |
| POST | `/api/v1/sessions/revoke-others` | account | End everything but the current session |
| DELETE | `/api/v1/sessions/{id}` | account | End one |

- Browser sessions last six calendar months from sign-in, enforced on the server. Apps hold a one-hour access token and a rotating refresh token (reuse of a spent refresh token revokes the device). Logout, revocation, suspension and the end of access override both.
- `X-PMS-Contract: 2` selects revision 2; an unknown revision is `426 unsupported_contract`.
- Login is protected by Google reCAPTCHA when the administrator configured keys (`captcha_failed` 403, `captcha_unavailable` 503: it fails closed); the browser flow for native apps is `/app-signin`.
- Members may be limited: `max_streams`, `max_devices`, `max_height`, `allow_transcoding`, `allow_download`. Refusals: `stream_limit_reached` (409), `device_limit_reached` (409), `quality_not_allowed` and `transcoding_not_allowed` (403).
- **Age limit** (PRO-05): `limits.max_age` (0 to 18, or null) and `limits.unrated` in `/api/v1/me/permissions`. A movie or show rated above it, or unrated when `unrated` is false, is outside the account's access like one of a library it was never given: lists, search, home, collections (which keep only the allowed movies), people, history, continue watching, lists shared by others and notifications leave it out, and its own addresses answer `404 not_found`: the title and its seasons and episodes, `/images/{id}`, `/artwork/{value}`, `POST /api/v1/playback` for its files and every `/stream/{token}/…` request of a session started before the limit.
- **Two-factor sign-in** (ACC-03, administrators): an account that turned on an authenticator app gets `401 two_factor_required` with `challenge_token`, `expires_in` (300) and `methods` from `auth/password`, `auth/code/verify`, `auth/login` and `POST /devices`, instead of a session or token; `POST /api/v1/auth/two-factor` finishes it (`two_factor_invalid` 422 with `attempts_left`, `two_factor_expired` 410 after 5 wrong codes or 5 minutes, `too_many_attempts` 429). Details: [contract §3.5](mobile-contract-v2.md#35-two-factor-sign-in-added-2026-12-21-additive), [SECURITY](SECURITY.md#two-factor-sign-in).
- Codes: `unauthenticated` (401), `invalid_credentials` (401), `csrf_invalid`, `forbidden`, `password_confirmation_required`, `invalid_password` (403), `not_found` (404, also an unknown `/api/` address or a method it does not take), `validation_failed` (422), `too_many_attempts` (429 with `Retry-After`), `bad_request` (another `4xx` the framework raises before a controller), `server_error` (500, an uncaught error; the details stay in the log), plus those in the contract.
- Web pages use their own form routes: `/login`, `/login/code`, `/login/password`, `/login/two-factor`, `/invite/{token}`, `/app-signin`, `/recover/{token}`, `/logout`, `/setup` while no account exists, `/account` (with `/account/two-factor`, `…/setup`, `…/enable`, `…/recovery-codes`, `…/disable`), `/servers`.

## Devices and pairing

Apps and televisions sign in once and keep a token of their own. Platforms: `android`, `ios`, `google_tv`, `webos`, `tizen`. Rules of tokens and scopes: [SECURITY](SECURITY.md#devices).

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/server` | anon | Lets an app check the address the user typed ([above](#sessions-and-identity-contract-revision-2)); `product` and `api` are kept for revision 1 apps. No software version |
| POST | `/api/v1/devices` | anon | An administrator's username and password for a token; `201`. Members get `403 password_not_allowed` and sign in with a code. With two-factor sign-in on, `401 two_factor_required` first |
| POST | `/api/v1/devices/pair` | anon | A code for a television to show; `201` |
| POST | `/api/v1/devices/pair/token` | anon | The television asks for its token |
| GET | `/api/v1/devices` | account | The account's devices that can still sign in |
| DELETE | `/api/v1/devices/{id}` | account | Remove one; `204`. A `view` device only itself (`403 forbidden` otherwise) |

The anonymous routes need no CSRF token, open no session and ignore an `Authorization` header, so an app may sign in again while still sending its old token. A browser (a request with `Origin` or `Sec-Fetch-Site`) that posts to `auth/code/verify`, `auth/password` or `auth/two-factor` must send JSON.

**With a password** (administrators only). Body `{ "username", "password", "name", "platform", "captcha_token"? }`; `captcha_token` is required when the server has CAPTCHA keys. `name` is 1 to 60 characters without control or invisible formatting characters. Answer:

```json
{
  "token": "…",
  "device": { "id": 3, "name": "My phone", "platform": "android", "scope": "full" },
  "account": { "id": 1, "username": "ana", "role": "member" }
}
```

The token appears only here (`Cache-Control: no-store`). `scope` is `view` for `google_tv`, `webos` and `tizen`, otherwise `full`. Errors: `401 invalid_credentials` (also for a disabled account), `403 password_not_allowed` (a member), `403 account_suspended`, `422 validation_failed`, `429 too_many_attempts` (the sign-in limits), and with CAPTCHA keys `400 captcha_required`, `403 captcha_failed`, `503 captcha_unavailable`.

**With a code.**

1. `POST /api/v1/devices/pair` with `{ "name", "platform" }` answers `{ "device_code", "user_code", "verification_url", "expires_in": 600, "interval": 5 }`. `device_code` is the television's secret; `user_code` is 8 characters shown as `XXXX-XXXX` (no vowels, no `0`, `1`, `I`, `O`).
2. The television shows `verification_url` (the web page `/pair`) and `user_code`. Someone signed in there types the code, sees the name and platform, and approves or refuses. `verification_url` followed by `?code=` and the code opens the question directly (for a QR code). The web accepts the code in any case, with or without the hyphen.
3. The television sends `POST /api/v1/devices/pair/token` with `{ "device_code" }`, no more often than every `interval` seconds:

| Answer | Meaning |
|---|---|
| `202` `{ "status": "authorization_pending" }` | Not decided yet; ask again |
| `200` as for a password sign-in | Approved; the scope is `view`, whatever the platform. Given once |
| `403 access_denied` | Refused, or the approving account was since disabled or had its sessions ended (password change) |
| `410 expired` | Older than 10 minutes, already used, or unknown; start again |
| `429 too_many_attempts` | Slow down (`Retry-After`) |

Limits (each `429` with `Retry-After`): 10 new codes per address in 10 minutes; 1000 codes waiting on the whole server; 120 polls per address per minute. On `/pair`, an account that typed 10 wrong codes in 5 minutes is refused every code for a while.

**List.** `{ "data": [{ "id", "name", "platform", "scope", "created_at", "last_used_at", "current" }], "meta" }`; `current` marks the device that asks. Removing a device ends its token and its playback sessions. The same list, with removal, is on the web page `/account` and, for administrators, on the page of an account.

**Requests with a token.** A request under `/api/` with `Authorization: Bearer …` is judged by the token alone: cookies are ignored, no CSRF token is needed, and a bad, ended or empty token is `401 unauthenticated`, never the cookie's session. Other schemes (such as `Basic` from a proxy) are ignored. HTML pages, `/images/` and `auth/login` do not accept tokens; an app loads pictures by their [signed addresses](#signed-picture-addresses). 

**Scopes.** A `full` device may call every `/api/v1` route the account may. A `view` device may only:

- read `me`, `devices`, the activity lists, the catalog (home, search, collections and titles), title `state` and `next`;
- create, read, seek and stop its playback sessions; search and download subtitles;
- set and clear watched, favorites and watchlist; take a title off *Continue watching*;
- `PATCH` its own identity with `preferred_audio_lang`, `preferred_subtitle_lang`, `subtitle_mode`, `view_mode`, `autoplay_next` and `night_audio` (boolean: the web player's night mode, remembered for the person).;
- sign out and remove itself.

Everything else is `403 forbidden`.

A `full` device finds the [catalog](#catalog-api) for viewing, the [libraries](#library-api) of its account and, for an administrator, the [administration API](#administration-api-apiv1admin-admin). Pictures have [signed addresses](#signed-picture-addresses). First-run setup, the TMDB token, approving a pairing code and changing one's own password stay on the web.

**CORS.** Answers of `/api/…` and `/artwork/…` routes, refusals included, carry `Access-Control-Allow-Origin: *` without credentials, so web apps of another origin work with a token and not with cookies. A preflight (`OPTIONS`, anonymous, `204`) allows the headers `Authorization`, `Content-Type`, `Accept-Language` and the methods `GET, POST, PUT, PATCH, DELETE, OPTIONS`. Cross-origin scripts may read `Retry-After` (`Access-Control-Expose-Headers`). An unknown API address, a method the address does not take and an uncaught server error carry them too, as problems: `404 not_found`, or `500 server_error` that never shows the error itself.

## Catalog

Web pages (profile), limited to the visible libraries:

| Method | Path | Page |
|---|---|---|
| GET | `/` | Home: a featured title, *Continue and next up*, *Recently added* |
| GET | `/movies`, `/shows` | 60 per page. `?q=` (part of a name), `state` = `unwatched`, `partial`, `watched`; `library`, `year`, `genre` (ids and year), `language` (ISO 639-1 of the language the title was made in); `sort` = `name`, `year`, `added`, `rating`, `played`; `reverse=1`; `view` = `grid`, `list`; `page`. An unusable value is ignored. `surprise=1` redirects to a random unwatched title with a present file among those matching, or shows the list with a message |
| GET | `/collections` | Collections with a movie that has a file in a library the account may see; 60 per page. `?q=` (part of a name; accents and typos forgiven), `page`. An unusable value is ignored |
| GET | `/collections/{id}` | The movies of one collection in release order, or `404` for a collection none of whose movies the account may see |
| GET | `/titles/{id}` | A movie or show (`?season=`); a season or episode redirects to its place on the show page; anything else answers `404` |
| GET | `/people/{id}` | A credited person: photograph, biography and dates (from TMDB, fetched after the first visit), the movies and shows the account may see that credit them, and the others TMDB credits them in; `404` when it may see none |
| GET | `/people/{id}/poster/{file}` | A small cover (TMDB `w185`) of a title in that person's filmography, from this server's cache, where it is kept 14 days; the server fetches it from TMDB when it is not there. `404` for a person whose page the account may not open and for a file that filmography does not name |
| GET | `/search?q=` | Collections, movies, shows, episodes and people; from 2 characters |
| GET | `/history` | `page` |
| POST | `/titles/{id}/watched` | Form posts with `value` = `1` or `0`; it answers with a redirect back. It takes a movie, show, season or episode |

`/about` (account) shows the license, the components and the TMDB attribution.

`GET /images/{id}` (profile) delivers local artwork through Nginx, with `Cache-Control: private, max-age=86400`; an image of a title the account may not see answers `404`. A Cast device gets the poster of a title through its grant instead (`/stream/{token}/poster`).

### Catalog API

JSON for apps and televisions: the same services, visibility and filtering as the web pages. Image fields are [signed addresses](#signed-picture-addresses) or `null`.

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/home` | profile | The featured title and the rows of the home page |
| GET | `/api/v1/search?q=` | profile | Collections, movies, shows, episodes and people; from 2 characters |
| GET | `/api/v1/collections` | profile | Collections of movies by name; `q`; paginated |
| GET | `/api/v1/collections/{id}` | profile | One collection with its movies, and `missing`: the released parts TMDB lists that are not on the server (`name`, `release_date`) |
| GET | `/api/v1/people/{id}` | profile | A credited person: `id`, `name`, `photo`, `biography`, `birthday`, `deathday`, `place_of_birth` (null until TMDB was asked, which the first request starts), `tmdb_url`, `imdb_url` (null where TMDB does not know it), `jobs` (`actor`, `director`, `writer`), `titles` (cards the account may see, each with `character`) and `filmography`: the other movies and shows TMDB credits them in (`kind`, `role`, `name`, `year`, `character`, `episodes`, and `title_id` when the title is on this server and the account may see it), null until TMDB was asked; it carries no covers. `404` when it may see none of their titles |
| GET | `/api/v1/libraries` | profile | Visible libraries: `id`, `name`, `kind` (`movies`, `shows`, `mixed`), `enabled`; paginated |
| GET | `/api/v1/titles?kind=` | profile | Movies (`movie`) or shows (`show`) as cards; paginated. `q`, `state`, `library`, `year`, `genre`, `language` (original language, ISO 639-1), `resolution`, `audio_lang`, `sub_lang`, `sort` and `reverse` as on `/movies`; an unusable value is ignored |
| GET | `/api/v1/genres?kind=` | profile | `id`, `name` of the genres to filter by; one page holding all |
| GET | `/api/v1/years?kind=` | profile | The years to filter by, newest first; one page holding all |
| GET | `/api/v1/titles/{id}` | profile | One movie, show, season or episode: facts, files and tracks, credits, the profile's state |
| GET | `/api/v1/titles/{id}/children` | profile | The seasons of a show or the episodes of a season; paginated |

`kind` is required on `titles`, `genres` and `years`: anything but `movie` or `show` is `422 validation_failed` with `errors.kind`. A page past the end of `titles` is empty; the web list shows its last page instead.

A card is `{ "id", "kind", "name", "year", "poster", "state", "percent", "position_ms", "duration_ms", "remaining_episodes", "resolution", "media_file_id", "season_number", "episode_number", "show_id" }`. `position_ms` is `0` unless partly watched. In `titles`, search results and the `recent` row, `resolution` and `media_file_id` are `null`, as in the web grid; `continue` has `media_file_id`, and the movies of a collection have both. `duration_ms` is the runtime of the title in `titles`, search results and the `recent` row; in `continue` and in the movies of a collection it is the duration of the file that plays (for a movie of a collection the runtime when no file can be played). It may be `null` while `position_ms` is above `0`, so take the progress from `percent`.

- **Home:** `{ "featured": { "title", "media_file_id", "backdrop", "overview" } | null, "continue": [card], "recent": [card] }`. `featured` is the first of `continue`, otherwise of `recent`; its `title` is a card. Each row holds at most 20. An account with nothing to show gets `featured: null` and empty rows.
- **Search:** `{ "collections": [collection], "movies": [card], "shows": [card], "episodes": [title], "people": [{ "name", "titles": [title] }] }`, where a `title` is as in [Activity](#activity). `q` as on `/search`; under 2 characters every list is empty, with `200`. Typos are forgiven for up to 60 searches a minute per account, then names are matched by their parts only (never `429`).
- **Collection** (list entry): `id`, `name`, `poster`, `state`, `movies`, `watched`; counted over the movies the account may see. A page past the end of `collections` is empty.
- **One collection:** `id`, `name`, `overview`, `poster`, `backdrop`, `state`, `movies`, `watched`, `next` (the first movie not watched to the end that can be played, or `null`) and `items` (cards in release order). `404 not_found` when the account may see none of its movies.

**Details** depend on `kind`. A title the account may not see is `404 not_found`, and so is one without a file, which has no page either. A title of a disabled library answers with `enabled: false` and nothing to play.

- **Movie:** `id`, `kind`, `name`, `original_name`, `year`, `release_date`, `overview`, `rating`, `content_rating`, `min_age` (the age `content_rating` stands for, null when unrated; added 2026-12-21), `duration_ms`, `resolution`, `poster`, `backdrop`, `genres` (`id`, `name`), `cast` (`id` for `/people/{id}`, `name`, `character`, `photo`: signed, of the leading actors), `directors`, `tagline`, `logo` (the title as a transparent picture, signed), `status`, `network`, `next_air_date`, `original_language`, `origin_country`, `imdb_id`, `trailer_url` (YouTube, to open outside the app; all null when TMDB says nothing), `collection` (`id`, `name`, or null), `enabled`, `state`, `favorite`, `watchlist`, `files`. `state` is the [state](#activity) without `title_id`.
- **Texts** (`overview`, `tagline`, and the `name` and `overview` of the episodes among a season's children) are in the language of the account where TMDB has them, otherwise in the server's `metadata.language`.
- **Show:** the same without `duration_ms`, `resolution`, `collection` and `files`. `state` is `state`, `episodes`, `watched`, `partial`. It adds `up_next`: `title`, `media_file_id`, `position_ms`, `kind` (`resume`, `next`, `start`, `again`), or null when nothing can be played.
- **Season:** `id`, `kind`, `season_number` (0 for specials), `show` (`id`, `name`, `year`), `enabled`, `state` as of a show.
- **Episode:** `id`, `kind`, `name`, `season_number`, `episode_number`, `show`, `overview`, `release_date`, `duration_ms`, `still`, `enabled`, `state` as of a movie, `files`.

A **file** is `id`, `name` (never a path), `status`, `duration_ms`, `part`, `version`, `video` (`codec`, `width`, `height`, `hdr_format`, or null), `audio` (`index`, `codec`, `channels`, `language`, `label`, `default`) and `subtitles` (`id`, `language`, `forced`, `sdh`, `format`). `index` and the subtitle `id` are what `POST /api/v1/playback` takes as `audio_stream_index` and `subtitle_id`.

**Children** of a show are its seasons with files, specials last: `id`, `kind`, `season_number`, `state`, `episodes`, `watched`, `partial`. Of a season, its episodes with files, the first first: `id`, `kind`, `name`, `season_number`, `episode_number`, `overview`, `duration_ms`, `still`, `state`, `position_ms`, `media_file_id` (null when nothing can be played). A movie or episode has none.

### Signed picture addresses

`GET /artwork/{signed}` (also `HEAD`; anonymous) delivers one picture for apps and televisions. The API gives the address; the client uses it as it is. No session, cookie or CSRF token is used and an `Authorization` header is not looked at: the value in the path is the credential. It works for 24 to 48 hours (the same value all day, UTC) while the account it was made for may see the picture; afterwards, ask the API again. `200` carries `Content-Type` (`image/jpeg` or `image/png`) and `Cache-Control: private, max-age=` at most `86400` and never past the expiry. Anything else, an altered, expired or foreign address included, is `404`. `OPTIONS` answers `204`. Without `encryption.key` the server gives no addresses.

## Activity

Everything here belongs to the profile selected in the session or on the device; no request names a profile. A title of a library the account may not see answers `404 not_found`, and its activity is left out of the lists (it stays stored).

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/continue-watching` | profile | Partly watched movies and the next episode of shows in progress; paginated |
| GET | `/api/v1/history` | profile | Viewings, latest first; paginated |
| GET | `/api/v1/titles/{id}/state` | profile | The profile's state of a title, with the position to resume at |
| GET | `/api/v1/titles/{id}/next` | profile | The episode to offer after this one |
| DELETE | `/api/v1/titles/{id}/continue` | profile | Take the movie or show of a title off *Continue watching* until it is played again; `204`. What was watched stays |
| PUT / DELETE | `/api/v1/titles/{id}/watched` | profile | Mark watched or unwatched (cascades for show/season); `204` |
| PUT / DELETE | `/api/v1/titles/{id}/favorite` | profile | Add to or remove from favorites; `204`, also when nothing changed. A season or episode: `422 validation_failed` |
| PUT / DELETE | `/api/v1/titles/{id}/watchlist` | profile | The same for the watchlist |
| GET | `/api/v1/favorites`, `/api/v1/watchlist` | profile | Entries `title`, `added_at`; latest first; paginated |
| GET | `/api/v1/lists` | profile | The person's own lists (`id`, `name`, `count`, `shared_with`: account ids) and those shared with them (`id`, `name`, `owner`, `count`), by name. `count` is of the titles this account may see |
| POST | `/api/v1/lists` | profile | `{ "name" }` (1 to 100 characters) → `201 { "id" }`. At most 100 lists of 1000 titles |
| GET | `/api/v1/lists/{id}` | profile | `id`, `name`, `owner`, `mine`, `shared_with` (empty unless `mine`), `items`: cards in the owner's order, only those this account may see. `404` for a list that is neither the person's nor shared with the account |
| PATCH | `/api/v1/lists/{id}` | profile | Owner only: `name`, and/or `shared_with` (every account that may read it, replacing the earlier choice; other accounts of the server only) → the list |
| DELETE | `/api/v1/lists/{id}` | profile | Owner only; the titles stay. `204` |
| PUT / DELETE | `/api/v1/lists/{id}/items/{title_id}` | profile | Owner only: a movie or show the person may see goes to the end of the list (one already on it keeps its place), or off it. `204` |
| PUT | `/api/v1/lists/{id}/order` | profile | Owner only: `{ "title_ids": [...] }`; titles not named keep their order after those named. `204` |

| GET | `/api/v1/notifications` | profile | The header bell: `data` (entries, newest first, at most 30, not paginated) and `meta` (`unread`, `window_days`) |
| POST | `/api/v1/notifications/read` | profile | `{ "ids": [...] }` (1 to 500) marks those notifications read, `{ "all": true }` everything there is now; `204` |

A `title` in these answers is `{ "id", "kind", "name", "year", "season_number", "episode_number", "show": { "id", "name", "year" } | null }`. `name` is empty for a season and for an episode without a known name.

- **Continue watching** entries: `title`, `kind` (`resume`, `next`), `position_ms`, `duration_ms`, `media_file_id` (the file to play: the one last played while present, otherwise the first), `last_activity_at`. Latest activity first; one entry per show. Titles without a present file and titles of disabled libraries are left out.
- **Notifications** of the last 30 days: new movies and episodes of what the account may see now, and for administrators a newer version of the server. An entry is `ids` (the notifications it stands for: send them to mark it read), `kind` (`movie`, `episodes`, `update`), `created_at`, `read` (all of them read), `title` (`{ "id", "kind", "name", "year" }`: the movie, or the show; null for an update), `episodes` (`{ "id", "name", "season_number", "episode_number" }`, by season and number; the episodes of one show added on one day make one entry) and `version` (an update's release tag, or the revision of a build from source). `meta.unread` counts notifications one by one. Ids the account does not hear of are accepted and change nothing it can see. The web uses `GET /notifications` (the page), `GET /notifications/panel` (the list alone, for the menu under the bell) and `POST /notifications/read` (`ids[]` or `all=1`).
- **History** entries: `id`, `title`, `started_at`, `ended_at`, `completed`, `target` (`browser`, `cast`). Reports at most 30 minutes apart make one viewing. Manual marks add none, and clearing a watched state removes none.
- **State** of a movie or episode: `title_id`, `state` (`unwatched`, `partial`, `watched`), `position_ms` (where to resume; 0 unless partial), `duration_ms`, `media_file_id` (null when nothing can be played now), `play_count`, `last_played_at`. Of a season or show: `title_id`, `state`, `episodes`, `watched`, `partial`.
- **Next**: `{ "data": { "title", "media_file_id", "position_ms", "duration_ms" } | null, "autoplay": true }`. `autoplay` is the profile's `autoplay_next`. Pass `?media_file_id=` with the file just played so that the other episodes it holds are skipped; without it the file last played counts. `data` is null after the last episode, for anything but an episode, and in a disabled library. Missing episodes are skipped.

Likes, dislikes and the suggestions of *Discover* (DSC-01 to DSC-04) are web pages only for now (`POST /titles/{id}/taste`, `POST /people/{id}/taste`, `/suggestions`, `/suggestions/wanted`, `/suggestions/hidden`, `POST /suggestions/mark`, `GET /suggestions/cover/{kind}/{tmdb id}/{file}`); their services (`TasteMarks`, `SuggestionPages`) are shaped for an endpoint later.

## Playback

Web page (profile): `/play/{media_file_id}` is the player. It answers `404` for a file the account may not play, holds no grant itself and creates one with the endpoints below. Library pages link to it. The page carries the position the selected profile resumes at in that file (0 unless partly watched), a movie or episode the file plays and, for a title split into files, the following part while it is present.

| Method | Path | Access | Purpose |
|---|---|---|---|
| POST | `/api/v1/playback` | profile | Decide mode and create a session with its grant; `201` |
| GET | `/api/v1/playback/{id}` | profile | Session status |
| POST | `/api/v1/playback/{id}/seek` | profile | Restart HLS at `{ "position_ms" }`; answers like the status request |
| DELETE | `/api/v1/playback/{id}` | profile | Stop and revoke; `204` |

A session belongs to the account and profile that created it. For anyone else, administrators included, and once it is revoked, expired or no longer permitted, these endpoints answer `404`.

Create request:

```json
{
  "media_file_id": 77,
  "target": "browser",
  "start_ms": 0,
  "audio_stream_index": null,
  "subtitle_id": null,
  "capabilities": {
    "containers": ["mp4", "webm"],
    "video": ["h264:high:5.1"],
    "audio": ["aac", "opus"],
    "max_height": 1080,
    "max_audio_channels": 2,
    "hdr": false,
    "audio_track_switching": false,
    "native_hls": false
  }
}
```

Response:

```json
{
  "id": "uuid",
  "mode": "remux",
  "reasons": ["container_unsupported"],
  "url": "/stream/{token}/hls/index.m3u8",
  "content_type": "application/vnd.apple.mpegurl",
  "start_offset_ms": 0,
  "duration_ms": 5400000,
  "audio_tracks": [{ "index": 1, "codec": "aac", "channels": 2, "language": "en", "label": null, "default": true, "selected": true }],
  "subtitles": [{ "id": 3, "language": "en", "forced": false, "sdh": false, "format": "srt", "url": "/stream/{token}/subtitles/3.vtt", "styled_url": null, "burn_in": false, "selected": false }],
  "markers": { "intro": { "start_ms": 62000, "end_ms": 141000 }, "credits": null },
  "thumbnails": { "urls": ["/stream/{token}/thumbnails/sheet-001.jpg"], "interval_ms": 10000, "width": 160, "height": 90, "columns": 10, "rows": 10, "count": 60 },
  "expires_at": "2026-12-04T22:00:00Z"
}
```

`thumbnails`: small frames of the file for the seek bar, or null until the background job made them. Frame `n` (from 0, up to `count - 1`) shows the source position `n × interval_ms` and sits on sheet `floor(n / (columns × rows))`, at column `n mod columns` and row `floor((n mod (columns × rows)) / columns)`, each `width` × `height` pixels. The rest of the last sheet is black. Positions are in the time of the file, like `markers`, whatever `start_offset_ms` is.

`markers`: the intro and the credits found by comparing the sound of the episodes of a season (docs/DATABASE.md, `media_markers`); each is null when none was found, always for movies. A client offers *Skip intro* or *Skip credits* while the position is inside one and seeks to its `end_ms`.

- The file is named by `media_file_id`, and the account must be allowed to play it ([SECURITY](SECURITY.md#playback-authorization)); otherwise `404`. `title_id` is not accepted until the catalog exists.
- `start_ms` is where playback begins: an HLS run starts at the keyframe before it; with Direct Play the player seeks there itself.
- A session started with a device token sets no cookie and belongs to the device; it is revoked when the device is removed or signs out.
- `target` is `browser` (default) or `cast`. For `cast`, `capabilities` is ignored and a server-side device profile applies, named by `cast_device`: `chromecast_google_tv` or `google_tv_streamer` (default: the administrator's setting). A cast is refused with `403 cast_disabled` while casting is off and `422 cast_unreachable` when the server's address cannot be used by a television ([STREAMING §9](STREAMING.md#9-google-cast)). Its response adds `cast`: `base_url` (the television is given `url` and the subtitle `url`s resolved against it), `title`, `subtitle` (episode, or null) and `image_url` (absolute, or null).
- `video` entries are `codec[:profile[:max level]]`; without a profile only the codec's ordinary profiles count ([STREAMING §3](STREAMING.md#3-decision-engine)). `max_audio_channels` (default 2) and `audio_track_switching` (default false) are optional. Profile language preferences are applied by the web player: without `audio_stream_index` the file's default track plays.
- `subtitles` lists every subtitle of the file. `url` is null for images and for text that cannot be converted. `styled_url` is set only for ASS/SSA: the script itself in UTF-8, for a client that draws it with its styles (STREAMING §7); null otherwise. `burn_in` is true for an image subtitle this client can have drawn into the video (video transcoding on): a new session with its `subtitle_id` does that (`mode` is then `video_transcode`), and a session without it removes it. Choosing a text subtitle with `subtitle_id` prepares it early.
- The token appears only in this response (`Cache-Control: no-store`). URLs are relative to the server.

Status response: `id`, `media_file_id`, `target`, `mode`, `status` (`ready` for Direct Play; otherwise `created`, `active`, `complete`, `idle`, `failed` or `stopped`), `start_offset_ms` (requested), `actual_offset_ms` (where the current HLS run really begins, null until it started), `error` (`stream_failed` or null; details are in the server log) and `expires_at`.

`422` with `code`: one of the error codes below, or `validation_failed`, `file_missing`, `file_not_ready` (the scan could not read the file, or has not yet), `subtitle_unavailable` (text that cannot be converted), `stream_limit_reached` (HLS only; Direct Play is not limited), `transcode_limit_reached` (another video is being converted; also from seek) or `not_streaming` (seek on a Direct Play session).

### Reason and error codes

`reasons` explain why Direct Play is not possible; a successful response in `direct` mode has none.

| Reason | Meaning |
|---|---|
| `container_unsupported` | The client cannot play this container, or this video codec inside it |
| `audio_track_not_default` | A non-default audio track was chosen and the client cannot switch tracks |
| `video_codec_unsupported` | Video codec |
| `video_profile_unsupported` | Video profile or bit depth |
| `video_level_unsupported` | Video level above the client's limit, or unknown |
| `video_resolution_unsupported` | Taller than the client's `max_height` |
| `hdr_unsupported` | HDR video, SDR client (also an error code) |
| `video_codec_not_streamable` | The video codec cannot be copied into HLS |
| `audio_codec_unsupported` | Audio codec |
| `audio_codec_not_streamable` | The audio codec cannot be copied into HLS |
| `image_subtitle_unsupported` | The chosen subtitle is an image and must be burned in (also an error code) |

| Error code | The file cannot be played because |
|---|---|
| `video_transcode_disabled` | Video transcoding is needed and not enabled |
| `image_subtitle_unsupported` | Only the chosen subtitle needs video transcoding, which is not enabled |
| `audio_transcode_disabled` | Audio transcoding is needed and not enabled |
| `hdr_unsupported` | HDR video would need conversion; there is no tone mapping |
| `hdr_transcode_unsupported` | HDR video would have to be re-encoded for another reason |
| `video_transcode_4k_unsupported` | A 4K source needs video transcoding the host is not cleared for |
| `transcode_target_unsupported` | The client does not declare the transcode output (H.264 or AAC) |
| `video_stream_missing` | The file has no video stream |
| `demo_mode` | `403`: the installation is a public demo and the file would not play by Direct Play (the same code answers every refused change, [SECURITY](SECURITY.md#public-demo)) |

Capabilities are a hint from an authenticated client. The server still enforces mode permissions and limits.

### Subtitle search

Subtitles from the internet ([STREAMING §7](STREAMING.md#subtitles-from-the-internet)). Profile required; the file must be one the account may play, otherwise `404 not_found`. The web request only reads and writes the database and queues jobs; a worker talks to the provider.

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/files/{id}/subtitle-search?language=ro` | What is known; nothing is asked of the provider. Without `language` the profile's `preferred_subtitle_lang` is used |
| POST | `/api/v1/files/{id}/subtitle-search` | Starts a search unless a recent result can be used. Optional body `{ "language": "ro", "retry": true }` (`retry` repeats a failed search at once). `202` while pending, otherwise `200` |
| POST | `/api/v1/files/{id}/subtitle-downloads` | Body `{ "result": "<id of a result>" }`; `202` with the download |
| GET | `/api/v1/subtitle-downloads/{id}` | State of a download |

State:

```json
{
  "file_id": 12, "language": "ro", "configured": true, "provider": "all",
  "has_subtitle": false,
  "status": "ready",
  "error": null,
  "results": [{ "id": "9f2c1a7e0b3d4c55", "release": "Ember.S02E05.720p.WEB.x264-GRP", "hearing_impaired": false, "season": 2, "episode": 5 }]
}
```

- `status` is `idle` (nothing asked yet), `pending`, `ready` or `failed`; `error` is then one of `unauthorized`, `rate_limited`, `unavailable`, `invalid_response`, `not_configured`. `has_subtitle` says whether the file already has a subtitle (of any kind) in that language.
- A result `id` is only valid for the file whose search returned it; the provider's own address is never sent to the client. Results are plain text and must be shown with `textContent`.
- Download: `{ "id": 5, "status": "queued" | "ready" | "failed", "error": null, "subtitle": null | { "id": 31, "language": "ro", "forced": false, "sdh": false, "format": "srt" } }`; `error` can also be `no_subtitle_file` or `invalid_subtitle`. When `ready`, `subtitle.id` can be played at once: the open session delivers `/stream/{token}/subtitles/{id}.vtt` (the player builds the address from its session) and new sessions list it in `subtitles`.
- Problems: `422 language_required` (the profile has none and none was given), `422 language_unsupported`, `422 not_configured` (no provider key), `422 not_recognized` (the file is no movie or episode yet), `404 unknown_result`, `429 rate_limited` (the server's own hourly caps on provider requests: `subtitles.searchesPerHour`, `subtitles.downloadsPerHour`).
- The profile language is `preferred_subtitle_lang` on the profile (`PATCH /api/v1/profiles/{id}`): an ISO 639-1 code, `pt-BR`, or `""` or `null` for none; anything else is `422 validation_failed`.

## Watch parties

Watching one file together. A party holds only where the file is and whether it plays; each member plays it through their own `/api/v1/playback` session, so access to the file is checked for every member, and a party code is not a credential. Anyone in the party may play, pause or move: the last change wins.

| Method | Path | |
|---|---|---|
| POST | `/api/v1/parties` | `{ "media_file_id", "position_ms"? }` → `201 { "code", "url": "/party/{code}" }`, the account in it, paused. `404` for a file the account may not play |
| GET | `/api/v1/parties/{code}` | The state below; also marks the member as present. `404` for an unknown or ended party, a non-member, or a member who lost access |
| PUT | `/api/v1/parties/{code}` | `{ "playing": bool, "position_ms": int }` → the new state; `422` for anything else |
| DELETE | `/api/v1/parties/{code}` | Leave; the party ends with its last member. `204` |
| GET | `/party/{code}` (web) | Joins the signed-in account and opens `/play/{file}?party={code}`; `404` as above |

State: `{ "code", "media_file_id", "playing", "position_ms", "changed_at_ms", "changed_by", "revision", "now_ms", "members": [{ "name", "you" }] }`. Where the party is now: `position_ms + (now_ms - changed_at_ms)` while `playing`. Members are those seen in the last 15 seconds; a party nobody asked about for 6 hours is over. The web player asks every 2 seconds and moves when it is more than 2.5 seconds away.

## Remote

A phone controls a player of the same account. Every open web player registers and reports every two seconds (every ten while its tab is hidden); a phone lists the account's players and leaves commands, which the player takes with its next report and does only when they still make sense. A player not heard from for 15 seconds is not listed and takes no commands. Only the account's own players are seen or controlled: another account gets `404`, the same as for a player that does not exist. Television tokens are refused (they watch; a phone of a full sign-in controls). No media and no grant pass here.

| Method | Path | |
|---|---|---|
| POST | `/api/v1/remote/players` | `{ "media_file_id", "state" }` → `201 { "id" }` (16 hex characters). `404` for a file the account may not play |
| PUT | `/api/v1/remote/players/{id}` | `{ "state" }` → `{ "commands": [{ "command", "value" }] }`, oldest first, each given once. `404`: register again |
| DELETE | `/api/v1/remote/players/{id}` | The page was left. `204` |
| GET | `/api/v1/remote/players` | `{ "data": [player] }`, the most recent first: `id`, `media_file_id`, `seen_ms_ago` and the state |
| POST | `/api/v1/remote/players/{id}/commands` | `{ "command", "value"? }` → `202`. `play`, `pause`, `skip_marker`, `next`; `seek` (milliseconds), `skip` (seconds, −3600 to 3600, not 0), `audio` (stream index), `subtitle` (id, 0 for off). At most 20 wait; older ones give way. `404` also for a player that stopped answering; `422` for anything else |
| GET | `/remote` (web) | The phone page |

State: `{ "title", "subtitle", "playing", "position_ms", "duration_ms", "audio": [{ "index", "label", "selected" }], "subtitles": [{ "id", "label", "selected" }], "marker": "intro"|"credits"|null, "has_next" }`; `playing` and `position_ms` are required, text is cut to 200 characters and lists to 64 entries, anything else is dropped.

## Streaming (grant token in path; no cookie)

| Method | Path | Purpose |
|---|---|---|
| GET, HEAD | `/stream/{token}/file` | Direct Play with byte ranges |
| GET | `/stream/{token}/hls/index.m3u8` | Playlist |
| GET | `/stream/{token}/hls/{segment}` | Init and media segments; `503` with `Retry-After` while a stream is starting |
| GET | `/stream/{token}/subtitles/{subtitle_id}.vtt` | WebVTT of a subtitle of the grant's file, in source time; with `?offset_ms=` the cues are moved that much earlier (Cast); `503` with `Retry-After` while a worker converts it |
| GET | `/stream/{token}/subtitles/{subtitle_id}.ass` | An ASS/SSA subtitle of the grant's file as UTF-8 ASS (`text/x-ssa; charset=utf-8`, `styled_url` of the session), in source time; `404` for other formats, another file, `offset_ms` or more than 20 MiB; `503` with `Retry-After` while a worker converts it |
| GET, HEAD | `/stream/{token}/thumbnails/sheet-NNN.jpg` | A sheet of seek-bar frames of the grant's own file (`thumbnails.urls` of the session); `404` for another number or file |
| GET, HEAD | `/stream/{token}/poster` | Poster of the title of a **cast** session; `404` without one |
| POST | `/stream/{token}/progress` | Where the player is ([below](#progress-reports)); `204` |

These endpoints send CORS headers (required by Cast), answer `OPTIONS`, and are exempt from CSRF because they carry no ambient credentials. An invalid, expired or revoked token returns `404`, and so does one whose account may no longer play the file.

### Progress reports

`POST /stream/{token}/progress` with a JSON body, no cookie and no CSRF token; the profile is the one of the grant:

```json
{ "position_ms": 754000, "state": "playing" }
```

- A player sends it every 10 s while playing, once on pause, seek and leaving the page, and with `"state": "ended"` when the file ends.
- `position_ms` is the position in the **file** (source time), not in the HLS playlist of a restarted stream ([STREAMING §5](STREAMING.md#5-hls-pipeline-remux-and-transcode)). It is capped at the file's duration, which the server takes from its own probe.
- `"release": true` (optional, default false) also ends the session: the report is stored and the grant revoked in one request, so that a separate stop cannot overtake the last position. A player sends it instead of `DELETE /api/v1/playback/{id}` when it closes a session in which something was played or moved, with `keepalive` when the page is left. A refused report ends nothing.
- `state` is `playing`, `paused` or `ended`. A `paused` report is stored like any other but does not count as use of the grant, so it keeps no stream running and does not extend the 4 hours.
- `204` also when nothing is stored: before 60 s, or for a file the catalog has not linked to a movie or episode. `422 validation_failed` for another body, including a `release` that is not true or false. `404` as for every streaming address; command-line trial grants report nothing.
- A file with several episodes counts for each. The end of a part that has a following one (`cd1` of two) leaves the title partly watched, resuming at the start of the next part.

A player starting a title reads `GET /api/v1/titles/{id}/state`, creates the session with that `media_file_id` and `position_ms` as `start_ms`, reports as above and, when an episode ends, asks `GET /api/v1/titles/{id}/next`. The web player gets the position with its page instead (the stored position of the file it opens; a position also carries over between versions of the same part, never to another part).

## Library pages

HTML pages with form posts; they need a selected profile. Ownership rules: [SECURITY](SECURITY.md#libraries). The pages under `/admin/…` have their JSON counterparts in the [administration API](#administration-api-apiv1admin-admin).

| Method | Path | Purpose |
|---|---|---|
| GET, POST | `/libraries` | List visible libraries; create one |
| GET | `/libraries/new` | Folder picker and form |
| GET, POST | `/libraries/{id}` | Show; save settings |
| POST | `/libraries/{id}/scan` | Start a scan |
| GET | `/libraries/{id}/folders/new` | Folder picker |
| POST | `/libraries/{id}/folders`, `/libraries/{id}/folders/{folder}/delete` | Add or remove a folder |
| POST | `/libraries/{id}/sharing`, `/purge-missing`, `/delete` | Share, purge missing entries, delete |
| GET, POST | `/admin/folders` | Administrator: list and give folders |
| POST | `/admin/folders/{id}/delete` | Administrator: take a folder away |
| GET | `/admin/review` | Administrator: movies and shows waiting for a record (`?page=`) |
| GET | `/admin/titles/{id}/match` | Administrator: one movie or show; `?q=` and `?year=` search TMDB |
| POST | `/admin/titles/{id}/match`, `/merge`, `/no-record`, `/automatic`, `/edit` | Choose a record (`tmdb_id`), merge into `into`, no record, withdraw corrections, keep a typed name and description |
| POST | `/admin/titles/{id}/rating` | Set the content rating by hand (PRO-05): `content_rating` (label, may be empty) and `rating_age` (0 to 18; empty: read from the label; both empty: unrated); kept through refreshes. With `automatic=1` instead, give it back to TMDB and look the title up again. Web only; the API has no route for it yet |
| GET | `/admin/files`, `/admin/files/{id}` | Administrator: files to look at and ignored ones; one file |
| POST | `/admin/files/{id}/movie`, `/episodes`, `/ignore`, `/recognize` | Say what a file is, ignore it, or hand it back to recognition |

### Library API

The same actions for apps, by the same rules. Every route needs a selected profile (`403 profile_required`); a `view` device gets `403 forbidden`. *c*: the password has to be confirmed first ([how](#administration-api-apiv1admin-admin)).

An account sees its own libraries and those shared with it, administrators all of them. A library the account may not see is `404 not_found`; a change to one it only has shared with it is `403 forbidden`. An account that is not an administrator uses only folders given to it ([SECURITY](SECURITY.md#libraries)); outside them the answer is `403 not_granted`, whether or not anything is there.

| Method | Path | *c* | Purpose |
|---|---|---|---|
| GET | `/api/v1/libraries/manage` | | The libraries as their management shows them; **paginated** (follow `meta.total`), with `can_create` beside `data` and `meta` |
| GET | `/api/v1/libraries/browse?library_id=&root=&path=` | | Folder picker: `has_media_roots`, `starts` (`root`, `path`), `folder` (`root`, `path`, `parent`, `children` as paths, at most 500) or `null`. With `library_id` limited as the library's owner is |
| POST | `/api/v1/libraries` | | Create and scan: `name`, `kind` (`movies`, `shows`, `mixed`), `root`, `path`, optional `scan_interval_minutes` (default 1440, `null` for manual scans only). `201` the library with `scanning` |
| GET | `/api/v1/libraries/{id}?q=&page=` | | One library (below) |
| PATCH | `/api/v1/libraries/{id}` | | `name`, `scan_interval_minutes`, `enabled`; what is not sent stays. Answers the library |
| POST | `/api/v1/libraries/{id}/scan` | | Optional `accept_empty`: ids of folders emptied on purpose. `202` `{ "queued" }`, `false` when a scan was already waiting or running (send the confirmation again then) |
| POST | `/api/v1/libraries/titles/{id}/scan` | | Scan the library of a movie or show (a season or episode stands for its show). `202` `{ "queued" }` |
| PUT | `/api/v1/libraries/{id}/kind` | | `kind`. `{ "changed" }` |
| POST | `/api/v1/libraries/{id}/folders` | | `root`, `path` (`""` is the whole media root, so it has to be sent). `201` `id`, `root`, `path` |
| DELETE | `/api/v1/libraries/{id}/folders/{folder}` | see below | `204`. Optional body `{ "delete_entries": true }` removes the folder's catalog entries too and takes *c*; anything but a JSON `true` keeps them (`409 folder_has_entries` when there are some). No file is touched |
| PUT | `/api/v1/libraries/{id}/sharing` | *c* | Replaces the sharing, so both are required: `everyone` (boolean), `accounts` (ids). `204` |
| POST | `/api/v1/libraries/{id}/purge-missing` | *c* | `{ "removed" }` |
| DELETE | `/api/v1/libraries/{id}` | *c* | Deletes the library and its catalog entries, not its files. `204` |

- A **library** is `id`, `name`, `kind`, `enabled`, `scan_interval_minutes`, `owner` (`id`, `username`, or `null`), `shared_with_everyone`, `group` (`own`, `shared`, `server`), `can_manage`.
- **One library** adds `counts` (`present`, `missing`, `error`), `scanning`, `last_run` (`status`, `started_at`, `message`; the message only for who manages) and `files`: `data` of `id`, `path` (relative to its folder, shown to everyone who sees the library, as on the web), `status`, `playable`, with its own `meta`, 100 per page; `q` filters by a part of the path. Who manages it also gets `folders` (`id`, `root`, `path`), `shared_with` (account ids) and `shareable_accounts`.
- Codes: `forbidden`, `not_granted` (403); `name_taken`, `overlap`, `scan_active`, `disabled`, `folder_has_entries` (409); `validation_failed`, `name`, `kind`, `interval`, `folder`, `folder_unreadable`, `unknown_root`, `root_missing`, `root_blocked`, `root_unreadable`, `unknown_account` (422).
- `folder` also covers a path longer than 4096 bytes and a folder whose name is not valid UTF-8; the picker does not offer such folders. Below a link that leads out of a given folder the answer is `not_granted` (here and on the web).

## Administration pages (`/admin`, admin)

HTML pages with form posts; they need the `admin` role and a selected profile. *Password*: needs a recently confirmed password or the `password` field ([SECURITY](SECURITY.md#administration)).

| Method | Path | Purpose |
|---|---|---|
| GET | `/admin` | Overview |
| GET | `/admin/users`, `/admin/users/{id}` | Accounts; one account with its identity, access and sessions (no account is created here: members join by invitation) |
| POST | `/admin/users/{id}/role`, `/password`, `/disable`, `/enable`, `/delete` | Change an account (*password*) |
| POST | `/admin/users/{id}/two-factor/disable` | Turn off another administrator's two-factor sign-in (lost phone); always asks for the acting administrator's password, audited |
| GET, POST | `/admin/invitations`, `/admin/invitations/review`, `/{id}/revoke`, `/{id}/resend` | Invite by email or link, preview what is shared, revoke, resend |
| GET, POST | `/admin/members`, `/admin/members/{id}` and `/grants/{gid}/revoke`, `/grants/revoke-all`, `/suspend`, `/restore`, `/limits`, `/sessions/{sid}/revoke` | Effective access and its sources, limits, suspension (*password*) |
| GET, POST | `/admin/mail`, `/mail/test`, `/mail/captcha`, `/mail/server` | SMTP, test message, reCAPTCHA keys, server name (*password*) |
| GET | `/admin/streams` | Playback sessions that can still be used |
| POST | `/admin/streams/{id}/stop` | Revoke a session |
| GET | `/admin/jobs?status=&page=` | Jobs and recent scans |
| POST | `/admin/jobs/{id}/retry`, `/cancel` | Retry or cancel a job |
| POST | `/admin/jobs/failed/retry`, `/admin/jobs/failed/delete` | Retry every failed job (one per kind of work), or delete them; the last run of a schedule entry stays |
| GET, POST | `/admin/settings` | Playback limits; save (*password*) |
| POST | `/admin/settings/cast` | Switch casting on or off (`castEnabled`) and choose `castDevice` (*password*) |
| POST | `/admin/settings/transcoding` | Switch video conversion on or off (`videoTranscodeEnabled`) and choose `videoTranscodeMaxHeight` and `videoEncoder` (*password*) |
| POST | `/admin/settings/reset` | Restore the configured values (*password*) |
| GET, POST | `/admin/health` | Recorded health check; ask the worker for a new one |
| GET | `/admin/integrations` | The scan trigger's key and address ([Integrations](#integrations)) |
| POST | `/admin/integrations/key`, `/admin/integrations/key/revoke` | Make (or replace) the integration key, shown once in the answer; revoke it (*password*, audited) |
| POST | `/admin/integrations/targets` | Add an ntfy topic or webhook: `kind`, `url`, `topic`, `token`, `secret`, `events[]` (*password*, audited) |
| POST | `/admin/integrations/targets/{id}/test`, `/admin/integrations/targets/{id}/delete` | Queue a test message; remove the target (*password*, audited) |

## Administration API (`/api/v1/admin`, admin)

For apps with a `full` token and for the browser (with CSRF). Every route needs the `admin` role and a selected profile (`403 forbidden`, `403 profile_required`); a `view` device gets `403 forbidden`. Changes are audited as on the [pages](#administration-pages-admin-admin).

**Confirmation (*c*).** Where the table says *c*, the password has to have been confirmed with `POST /api/v1/auth/confirm` `{ "password" }` in the last 15 minutes, per device or browser session; otherwise `403 password_confirmation_required`. These routes take no password of the one acting in their body. The library routes marked *c* work the same way.

Paths below are relative to `/api/v1/admin`. Lists are paginated unless they say *one page*.

### Server, jobs, streams and health

| Method | Path | Purpose |
|---|---|---|
| GET | `/overview` | `setup_open`, `accounts`, `streams` (in use), `waiting` and `failed` jobs, `problems` (failed health checks; `null` before the first check) |
| GET | `/jobs?status=` | Jobs, newest first: `id`, `type`, `name`, `details`, `status`, `progress`, `attempts`, `max_attempts`, `cancel_requested`, `error`, `created_at`, `updated_at`. `meta.counts` holds the number of every status; an unknown `status` gives all |
| GET | `/scans` | The 20 newest scans with their counts; one page |
| GET | `/activity` | Processes, running and waiting jobs, recent ones, library progress; with `?glance=1` only `state` and `summary`. `no-store` |
| POST | `/jobs/{id}/retry`, `/jobs/{id}/cancel` | `204`; `404 not_found`; `409 job_not_retriable` or `job_not_cancellable` |
| GET | `/playback-sessions` | Sessions that can still be used: `id`, `username`, `profile`, `file`, `target`, `mode`, `status`, `started_at`, `seen_at`, `in_use`; one page |
| DELETE | `/playback-sessions/{id}` | Revoke a session: `204`; `404 not_found` |
| GET | `/health` | `checked_at` (`null` before the first check), `requested`, `worker_connected`, `results` (`status`, `name`, `detail`) |
| POST | `/health` | Ask the worker for a check: `202` with `queued`, `false` when one is already waiting or running |

### Settings

Every write answers the settings, as `GET` does.

| Method | Path | *c* | Purpose |
|---|---|---|---|
| GET | `/settings` | | `values`, `ranges` (`min`, `max`), `transcoding` (`enabled`, `max_height`, `heights`, `encoder`, `encoders`), `cast` (`enabled`, `device`, `devices`, `problem`, `base_url`), `media_roots`, `cache_path` |
| PATCH | `/settings` | *c* | Any of `max_streams`, `stream_idle_seconds`, `completed_cache_minutes`, `grant_idle_hours`, `grant_lifetime_hours`, `cache_limit_gib`, `cache_hard_limit_gib`, as whole numbers; at least one. What is not sent stays |
| PUT | `/settings/cast` | *c* | `enabled` (boolean) and `device`, both required |
| PUT | `/settings/transcoding` | *c* | `enabled` (boolean), `max_height` (number) and `encoder`, all required |
| POST | `/settings/reset` | *c* | Restore the configured values |

A refused value is `422 validation_failed` with `errors` by field; a body that leaves out a required part changes nothing.

### Accounts

| Method | Path | *c* | Purpose |
|---|---|---|---|
| GET | `/users` | | `id`, `username`, `role`, `disabled` |
| GET | `/users/{id}` | | The same with `is_self`, `identity`, `libraries` (`id`, `name`) and `devices` (as in [the device list](#devices-and-pairing)) |
| PUT | `/users/{id}/role` | *c* | `role`. `{ "disabled_libraries" }` |
| PUT | `/users/{id}/password` | *c* | `password`. `204`; the devices, sessions and streams of the account end |
| POST | `/users/{id}/disable`, `/users/{id}/enable` | *c* | `204` |
| DELETE | `/users/{id}` | *c* | `204`; `422` while the account owns libraries |
| DELETE | `/users/{id}/devices/{device}` | *c* | Remove a device: `204` |

On one's own account `role`, `password`, `disable`, `enable` and delete are `403 own_account`: an app cannot change its own password, which would end its token (the web page `/account` does that). Unknown accounts, profiles and devices are `404 not_found`.

### Folder access

| Method | Path | *c* | Purpose |
|---|---|---|---|
| GET | `/folders` | | `grants` (`id`, `account_id`, `username`, `root`, `path`) and `accounts` (`id`, `username` of the members); not paginated |
| POST | `/folders` | *c* | `account_id`, `root`, `path` (`""` is the whole media root). `204`; `409 grant_exists`; `422` as for [library folders](#library-api) and `unknown_account` |
| DELETE | `/folders/{id}` | *c* | `{ "disabled_libraries" }`: libraries no longer covered are disabled, nothing is deleted |

### Files

What a file is (REC-06). The choice stays through later scans; the file itself is never changed. No confirmation, as on the web.

| Method | Path | Purpose |
|---|---|---|
| GET | `/files?state=` | Files to look at (`review`, the default) or `ignored`: `id`, `library_id`, `library_name`, `path`, `status`, `state`. `meta.counts` holds both numbers |
| GET | `/files/{id}` | The same with `library_kind`, `folder`, `parsed` (`kind`, `title`, `year`, `season`, `episodes`, `part`, or `null`) and `played_by` |
| POST | `/files/{id}/movie` | `name`, optional `year` and `part` (default 1). `{ "title_id" }` |
| POST | `/files/{id}/episodes` | `name`, `season`, `episodes` (list of numbers), optional `year`. `{ "title_id" }` |
| POST | `/files/{id}/ignore`, `/files/{id}/recognize` | Ignore it, or hand it back to recognition: `204` |

### Titles

Which record a movie or show is (REC-05, REC-06). Seasons and episodes are `404 not_found`, except for `refresh`. No confirmation.

| Method | Path | Purpose |
|---|---|---|
| GET | `/review` | Movies and shows waiting for a record: `id`, `kind`, `name`, `year`, `reason`, `candidates` (`tmdb_id`, `name`, `original_name`, `year`, `overview`) |
| GET | `/titles?q=` | Movies and shows by a part of the name, matched or not; at most 50 in all, nothing without `q`. `id`, `kind`, `name`, `year`, `state`, `match_locked`, `tmdb_id`, `reason` |
| GET | `/titles/{id}/match` | `title` (with `overview`), `files` (`id`, `name`), `reason`, `candidates`, `can_search` |
| GET | `/titles/{id}/search?q=&year=` | Records TMDB has for a text, by default the title's name; one page. `409 tmdb_not_configured`, `502 metadata_unavailable` |
| POST | `/titles/{id}/match` | `tmdb_id`. `204`; `409 taken` with `title_id`, the title that already is that record |
| POST | `/titles/{id}/merge` | `into`: give the files to that title. `{ "title_id" }` |
| POST | `/titles/{id}/no-record`, `/titles/{id}/automatic` | No record, or withdraw all corrections: `204` |
| PATCH | `/titles/{id}` | `name`, `overview`: a changed field is locked against lookups. A field not sent, or an `overview` of `null`, stays; an empty `overview` removes the description; an empty `name`, or one that is no string, and an `overview` of another type are `422 validation_failed`. `204` |
| POST | `/titles/{id}/refresh` | Look the movie or show up again: `202`; `404` without a TMDB token, `409 nothing_to_refresh` |

An unauthenticated `GET /ping` returns only `204` for container health checks.

## Integrations

### Scan trigger

`POST /api/v1/integrations/scan` (ADM-08) lets Sonarr, Radarr or a script ask for a scan after a file arrived. The route is anonymous (listed in `DeviceRoutes`: no session, no CSRF token) and checks its own credential, the **integration key** made on `/admin/integrations`:

- in the header `X-Api-Key: <key>`, or
- as the password of HTTP Basic authentication (`Authorization: Basic base64(<any user name>:<key>)`), which is what the *Webhook* connection of Sonarr and Radarr sends.

The key is compared in constant time with the keyed hash that is stored. A request with **any query string** is `400 query_not_allowed`, even with a right key in a header: a key in the address would reach access logs. A missing or wrong key is `401 unauthenticated` with `WWW-Authenticate: Basic`; ten of them from one address (an IPv6 /64 counts as one) in 10 minutes make further calls from it `429 too_many_attempts` with `Retry-After`, the right key included, until the allowance refills (one call a minute). Calls with the right key use none of it.

The body is a JSON object of at most 256 KiB (else `400 invalid_body` or `413 body_too_large`), one of:

- `{ "path": "/media/tv/Show" }` from a script; `{}` or no body scans every enabled library;
- the webhook of Sonarr (`eventType`, `series.path`, `episodeFile.path` or `episodeFile.relativePath`) or Radarr (`eventType`, `movie.folderPath`, `movieFile.path` or `movieFile.relativePath`). A relative file path is taken below the series or movie folder. Other members are ignored.

`eventType` `Test` (the *Test* button of Sonarr and Radarr) answers `200 { "test": true, "libraries": [] }` and scans nothing. Otherwise each path is compared, as text, with the folders of the enabled libraries (`pms.mediaRoots` key path plus folder): a path at or below a folder scans that library. When no folder matches (paths inside the container of Sonarr or Radarr usually differ from the server's), every enabled library of the sender's kind is scanned: shows and mixed libraries for Sonarr, movies and mixed libraries for Radarr, all of them for a plain path. Relative paths and paths with `..` or control characters count as no path. The scans are incremental and not added twice while one waits or runs for the library: `202 { "test": false, "libraries": [ids] }`. Nothing is read from or written to a media folder by the request itself.

### Outgoing notifications

Not an endpoint of this server but what it sends (ADM-09), from the worker, to the targets on `/admin/integrations`:

- **ntfy:** `POST <server>/` with ntfy's JSON publishing body `{ "topic", "title", "message", "tags", "click" }` and, with a token, `Authorization: Bearer <token>` (format from docs.ntfy.sh/publish, read 2026-12-21).
- **Webhook:** `POST <address>` with `Content-Type: application/json`, `X-PMS-Event: <event>` and, with a secret, `X-PMS-Signature: sha256=<hex HMAC-SHA256 of the raw body under the secret>`. The body: `event` (`titles`, `requests`, `updates` or `test`), `title`, `text`, `url` (a page of this server), `items` and `server` (this server's address). `items` for `titles`: movies `{ "kind": "movie", "name", "year", "url" }` or one show `{ "kind": "show", "name", "year", "url", "episodes": [{ "season", "episode", "name" }] }`; for `updates`: `{ "kind": "update", "version" }`; empty for the others.

New movies found in one run are one message; the new episodes of a show and day are one message each. Any 2xx counts as delivered; 408, 429, 5xx and network errors are tried again (3 attempts, 30 s then doubling); other 4xx fail at once. Redirects are not followed.

## Versioning

Additive changes stay in `v1`. Breaking changes create `v2`.

## Web routes added 2026-12-10

- `POST /titles/{id}/continue/remove` (profile; marks the movie or show unwatched, the history stays), `POST /titles/{id}/rescan` (library manager), `POST /titles/{id}/refresh` (administrator)
- `GET /account`, `POST /account/password`, `POST /account/devices/{id}/delete`
- `GET /pair` (account; `?code=`), `POST /pair` (`code`, `action` = `approve` or `deny`)
- `POST /admin/users/{id}/devices/{device}/delete` (administrator, *password*)
- `POST /libraries/{id}/kind`, `GET /libraries/{id}?q=&page=`
- `GET /admin/setup`, `POST /admin/setup/tmdb`, `POST /admin/setup/tmdb/remove`, `GET /admin/jobs/status`

Profile bodies also take `preferred_audio_lang`, `preferred_subtitle_lang`, `subtitle_mode`, `view_mode`, `autoplay_next` and `night_audio`.

`POST /api/v1/playback` may set the `pms_playback` cookie. `stream_limit_reached` also applies per account; a subtitle download `error` can be `interrupted`.
