# Design: API for native and TV clients

Date: 2026-12-10. Status: draft, waiting for the owner's approval.

## 1. Intent

The owner wants apps for Android, iOS, Google TV, LG (webOS) and Samsung (Tizen), for watching **and** administering. This work makes the server ready for them: it builds the API, not the apps.

Native clients were out of scope for 1.0 (REQUIREMENTS §5) and token authentication was deferred (ARCHITECTURE §8). This design changes both.

Success: a client written only from the API description can connect to a server, sign in, pick a profile, browse, search, play, resume and mark titles; a phone app can also do what the administration pages do.

## 2. Goals, non-goals, anti-goals

Goals: one JSON API for every client; per-device sign-in that can be listed and revoked; TV sign-in without typing a password; artwork usable from TV web apps.

Non-goals: the apps themselves; changing one's own password through the API; push notifications; offline downloads; automatic server discovery on the network; first-run setup and entering the TMDB token through the API (they stay on the web).

Anti-goals: a second API that duplicates rules; any weakening of the web sign-in or CSRF protection; a TV that anyone with the remote can administer; a new service or dependency.

## 3. Constraints

- All rules in `CLAUDE.md` apply. In particular PHP-FPM only queues jobs, and nothing writes under a media root.
- Existing web behavior and existing `/api/v1` behavior with a session cookie do not change.
- Services hold the rules; the new controllers call the services the web pages call. Logic that today lives in a web controller moves into a service so both use it.
- All user-visible text through `lang()`, English and Romanian.
- Televisions are unlikely to accept the server's private certificate authority (DEPLOYMENT), so TV use needs a publicly trusted certificate **(validate per model)**.

## 4. Approaches

| Approach | Trade-off |
|---|---|
| **A. Same `/api/v1`, plus a token per device** (chosen) | One API and one set of rules; web unchanged. The two classes that hold sign-in and profile state need a second storage, and security tests. |
| B. Apps use the session cookie and CSRF token like a browser | Least authentication work, but the session ends after 7 idle or 30 total days, and cookies are unreliable in TV web apps **(validate)**. |
| C. A separate client API with screen-shaped responses | Simpler apps, but two APIs and duplicated code. |

The owner picked A, including that a TV connected by code can only watch.

## 5. Devices and authentication

### Tokens

- Shield's access tokens (already in the project) issue and hash the secret. A `devices` table (migration) holds, per token: account, name, platform, scope, selected profile with its PIN mark and last use, password-confirmation time, created and last-used times.
- Clients send `Authorization: Bearer <token>`. Tokens are accepted on `/api/v1/*` and artwork only, never on HTML pages.
- A request with an `Authorization` header is judged by the token alone: cookies are ignored, CSRF is not required, and a bad token is `401 unauthenticated` with no fallback to a session. A request without the header behaves as today.
- `SignInService` and `ActiveProfile` read and write their state through one interface with two implementations: the CI session and the device row.
- A device token ends after 90 days without use (builder-visible setting), with no absolute limit. It also ends on sign-out, removal from the device list, password change, account disable or delete. Ending a token revokes the playback grants that device started, using the existing per-browser column.
- Profile PIN rules are the web's: a protected profile locks after 30 idle minutes.

### Two scopes

| Scope | Obtained by | May do |
|---|---|---|
| `view` | Pairing code, or any sign-in from a TV platform | Select profiles, list libraries, browse, search, play, choose and download subtitles, change the profile's playback preferences, watched, favorites, watchlist, history, sign itself out |
| `full` | Username and password, from a phone or tablet | Everything the account may do on the web, within the API: also profile management, libraries, administration |

- `platform` is one of `android`, `ios`, `google_tv`, `webos`, `tizen`. The three TV platforms get `view` whatever the sign-in method (builder's call within the owner's choice; the platform is declared by the app, so this guards honest apps, not a forged request).
- On a `view` device, `PATCH /api/v1/profiles/{id}` takes only the selected profile's `preferred_audio_lang`, `preferred_subtitle_lang`, `subtitle_mode`, `view_mode` and `autoplay_next`; name, avatar, language, PIN, creating and deleting need `full`.
- A `view` device unlocks a protected profile with its PIN only, never the account password.
- Changing one's own password stays on the web, so it ends every device token of the account.

Refusal outside the scope: `403 forbidden`. Sensitive actions additionally need `POST /api/v1/auth/confirm` within the last 15 minutes, per device (`403 password_confirmation_required`), wherever the web asks for the password.

### Endpoints

| Method | Path | Access | Purpose |
|---|---|---|---|
| GET | `/api/v1/server` | anon | `{ "product": "pms", "api": 1 }`, so an app can check the address typed by the user. No version of the software |
| POST | `/api/v1/devices` | anon | `{ username, password, name, platform }` → token, scope by platform. Same throttling as sign-in |
| POST | `/api/v1/devices/pair` | anon | `{ name, platform }` → `device_code` (secret), `user_code` (8 characters, no look-alikes), `verification_url`, `expires_in` 600, `interval` 5 |
| POST | `/api/v1/devices/pair/token` | anon | `{ device_code }` → `authorization_pending`, `expired`, or the token (`view` scope), once |
| GET | `/api/v1/devices` | account | The account's devices |
| DELETE | `/api/v1/devices/{id}` | account | Revoke one; a `view` device only itself |

- Web: a new page `/pair` where a signed-in user types the code, sees the device name and platform, and approves or refuses. The account page lists devices with a remove button; the administrator's account page does the same for any account.
- Pairing is rate limited per address, pending codes are capped, codes are stored hashed and expire. The anonymous routes are listed explicitly in `app/Config/Filters.php`. Pairing, approval and revocation go to the audit log.
- A television shows `verification_url` and `user_code` (and may draw a QR code itself).

### CORS

`/api/v1/*` and artwork answer preflights and send `Access-Control-Allow-Origin: *` **without** credentials, allowing `Authorization`, `Content-Type`, `Accept-Language`. Needed by webOS and Tizen web apps, whose origin is not the server's. Cookie requests stay unreadable cross-origin.

## 6. Catalog and playback

New endpoints (profile access), from the services behind the web pages, with the same visibility and filtering rules:

| Method | Path | Purpose |
|---|---|---|
| GET | `/api/v1/home` | Featured title, *Continue and next up*, *Recently added* |
| GET | `/api/v1/libraries` | Visible libraries |
| GET | `/api/v1/titles` | Movies or shows, with the filters and sorting of the web lists (replaces the unbuilt filter set in API.md where they differ) |
| GET | `/api/v1/titles/{id}` | Details, files, tracks, credits, profile state |
| GET | `/api/v1/titles/{id}/children` | Seasons or episodes |
| GET | `/api/v1/search?q=` | Collections, titles, episodes, people |
| GET | `/api/v1/genres`, `/api/v1/years` | Filter choices, by kind |
| GET | `/api/v1/collections`, `/api/v1/collections/{id}` | Collections |
| DELETE | `/api/v1/titles/{id}/continue` | Remove from *Continue* |

Pagination, errors and `404` for hidden objects follow API.md. Resolution and track-language filters ship only if the web lists already support them.

**Playback needs no new endpoints.** `POST /api/v1/playback` already takes the client's capabilities, `/stream/{token}/…` needs no session and already allows cross-origin requests, and progress is reported with the grant. Native clients declare what their player supports (for example `mkv`). To verify per platform: capability values, HLS fMP4 and WebVTT support **(validate on devices)**.

### Artwork

Image fields in API responses are signed relative URLs `/artwork/{signed value}`, because TV web apps cannot add headers to images. The signature (HMAC with the installation key) covers image, account and expiry; expiry is rounded to a day boundary (24–48 h left) so URLs stay cacheable. Visibility is checked again on every request. Like a playback grant, whoever holds the URL sees that one picture until it expires; the paths are redacted from access logs. `/images/{id}` stays for the web.

## 7. Administration API

Under `/api/v1/admin` and `/api/v1/libraries`, `full` scope only, with the web's rules: administrator role where the web requires it, `LibraryAccess` for libraries (owners manage their own), password confirmation where the web asks, audit records as today.

Covers what the web pages do today: libraries, folders, folder picker, scan, kind, sharing, purge missing, delete; folder access; files to look at and corrections; title matching, merge, edit, refresh and rescan; accounts and their profiles and devices; jobs; active streams; settings (limits, casting, conversion, reset); health; overview.

The route table in API.md ("Administration API (not built yet)") is the starting point and is corrected to match the web's actions.

## 8. API description

`docs/openapi.yaml` (OpenAPI 3.1) describes every `/api/v1` route, for the app developers. A test fails when a registered API route is missing from it. No new dependency.

## 9. Tests

Required: anonymous refusal on every new route; scope refusal for `view` tokens; no cookie/token mixing and CSRF still enforced for cookie requests; revocation (each cause) including grants; pairing expiry, reuse, throttling; profile PIN with a device; hidden libraries on every catalog and artwork route; signature tampering and expiry; admin routes for members.

## 10. Stages

Each stage gets its own implementation plan and is usable alone.

1. Devices: tokens, pairing, scopes, `/pair` and device lists, CORS, `/server`.
2. Viewing: catalog, home, search, collections, artwork, OpenAPI.
3. Administration API.

Documents updated along the way: API, SECURITY, DATABASE, ARCHITECTURE (new ADR), REQUIREMENTS §5, STREAMING if device checks change it, TASKS, CHANGELOG.

## 11. Left to the builder

Class and table details, controller split, response field names (following API.md conventions), and how Shield's authenticator is switched for token requests.
