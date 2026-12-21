# Mobile contract, revision 2

Owner of this contract: the **server** repository. The Android app consumes it. Both sides use the same payloads: [`docs/contracts/mobile-v2/`](contracts/mobile-v2/) holds JSON Schemas (`schemas/`), sanitized examples (`examples/`) and `index.json`, which lists every example with its method, path, status and schema. The server test `ContractV2Test` validates every real response against the schemas and every example against its schema, so the files cannot drift from the code.

- Contract revision: **2** (`contract_revision` in `GET /api/v1/server`).
- Transport: HTTPS, JSON, `snake_case`, UTC timestamps in ISO 8601 (`2026-12-13T10:00:00Z`). Errors are `application/problem+json` ([API](API.md#conventions)).
- Additive: every `/api/v1` route of revision 1 keeps working. Revision 2 adds routes and fields. Breaking changes will use a new revision and `/api/v2`.
- Each server is independent. An app stores credentials **per server origin** and never sends one server's credential to another.

## 1. Version negotiation and server identity

`GET /api/v1/server` (anonymous, no CSRF, no cookie):

```json
{
  "product": "pms",
  "api": 1,
  "contract_revision": 2,
  "api_revisions": [1, 2],
  "capabilities": ["email_code_login", "invitations", "refresh_credentials", "native_authorization", "tv_pairing", "effective_permissions", "sessions", "two_factor"],
  "instance_id": "d3b07384-d9a0-4c9b-8a2e-0f0e6c1b2a11",
  "server_name": "Living room",
  "login": { "member": ["email_code"], "admin": ["password", "email_code"], "code_length": 6, "code_ttl_seconds": 900, "resend_after_seconds": 60 },
  "captcha": { "provider": "recaptcha_v2" | "recaptcha_v3", "required": true, "site_key": "…" },
  "mail_configured": true
}
```

- A server of revision 1 has no `contract_revision`. An app that needs revision 2 **must stop** (show “this server is too old”) and must not fall back to a username and password for members.
- `instance_id` is random, stable for the life of the installation (it survives restarts and updates; a restore from backup keeps it) and **not secret**. It lets an app notice that an address now answers with a different server. It never establishes trust: trust is the HTTPS certificate of the origin the user chose. An app compares the id only to detect change and asks the user before continuing on a different id.
- `captcha` is `null` when the administrator did not configure it. That is reported, never hidden. When `required` is true the app uses [native authorization](#6-native-sign-in-browser-assisted) because reCAPTCHA cannot run in a native view.
- Optional request header `X-PMS-Contract: 2`: a server that cannot serve that revision answers `426` `unsupported_contract` with `supported: [1]`. Without the header every route behaves as revision 1 would, except where noted below.

## 2. Invitations

An invitation never creates a session. The first successful code verification accepts it and signs in in one operation.

`GET /api/v1/invitations/{token}` (anonymous). Changes nothing: no use is consumed by a visit, a mail scanner or a code request.

| Status | Body |
|---|---|
| 200 | `{ "invitation": { "kind": "email" or "link", "server_name", "email_hint": "a***@example.com" (email kind only), "expires_at": null or time, "grants_summary": ["All libraries"] } }` |
| 404 `invitation_not_found` | Unknown token. Also used for revoked, expired, used up or malformed tokens: one answer, so tokens cannot be probed |

## 3. Email code login (members and administrators)

The code is a **six-character decimal string, leading zeros kept** (`"004217"`), valid **15 minutes**, **single use**, at most **5 wrong guesses** (the 5th wrong guess ends the transaction), resend after **60 seconds**; a resend invalidates the previous code. The code is bound to purpose, server, email, invitation and transaction.

### 3.1 Start: `POST /api/v1/auth/code/start`

Body: `{ "email", "purpose": "login" | "invitation", "invitation_token"?, "captcha_token"?, "client"? }`.

- `client` is `{ "kind": "browser" | "app", "name"?, "platform"? }` (default browser).
- `captcha_token` is the reCAPTCHA response, verified on the server whenever the server says `captcha.required`.

| Status | Meaning |
|---|---|
| 202 | `{ "transaction_id", "method": "email_code", "code_length": 6, "expires_in": 900, "resend_after": 60, "attempts_left": 5 }`. **The same answer for every well-formed email**, whether or not a message was sent. A message is sent only to an address that is a member, an administrator, or the target of a valid invitation presented in the request |
| 400 `captcha_required` | The server requires a challenge and none was sent (`detail` says whether to use [native authorization](#6-native-sign-in-browser-assisted)) |
| 403 `captcha_failed` | The challenge did not verify. There is no silent bypass and no fallback |
| 422 `validation_failed` | Malformed email or body; `errors.email` etc. |
| 429 `too_many_attempts` | `Retry-After` seconds. Limits per recipient, address and transaction |
| 503 `mail_not_configured` | The administrator has not configured mail; nobody can receive a code. Local administrator recovery stays possible on the server host |

### 3.2 Resend: `POST /api/v1/auth/code/resend`

Body `{ "transaction_id", "captcha_token"? }`. `202` as for start (new code, old one invalid, counters of wrong guesses restart for the new code, never the 60-second rule); `429 too_many_attempts` with `Retry-After` if fewer than 60 seconds passed; `410 transaction_expired` for an unknown, finished or expired transaction.

### 3.3 Verify: `POST /api/v1/auth/code/verify`

Body `{ "transaction_id", "code", "client"? }` (same `client` as at start; the one given at start wins).

| Status | Meaning |
|---|---|
| 200 browser | `{ "account", "identity", "csrf_token", "session": { "expires_at" } }` and a `Secure; HttpOnly; SameSite=Lax` cookie. `expires_at` is six calendar months after sign-in and is enforced by the server |
| 200 app | [Credentials](#7-credentials-renewal-and-sessions): `{ "account", "identity", "device", "access_token", "access_expires_in", "refresh_token" }`. They work for catalogue requests immediately |
| 422 `invalid_code` | Wrong code; `{ "attempts_left": n }` in the body |
| 410 `transaction_expired` | Expired, used, superseded by a resend, or out of guesses. Start again |
| 403 `access_expired` / `account_suspended` | The membership ended or was suspended. A link never restores suspended access |
| 429 `too_many_attempts` | Slow down |

A first verification for an invitation accepts it atomically: the remaining uses are rechecked in the same transaction, and two clients racing for the last use cannot both succeed. Repeating the acceptance by the same recipient is idempotent (same account, no second use consumed). An existing member accepting another invitation gains its grants without a duplicate account or any change of role.

### 3.4 Administrator password: `POST /api/v1/auth/password`

Body `{ "username", "password", "captcha_token"?, "client"? }`. Only administrators may use a password: a member gets `403 password_not_allowed` (same body shape for a wrong password: `401 invalid_credentials`, so members are not revealed). Success is as for code verification. An administrator may choose password or code at every login.

### 3.5 Two-factor sign-in (added 2026-12-21, additive)

An administrator may turn on an authenticator app on the web account page (TOTP, RFC 6238: SHA-1, 6 digits, 30 s). The server then announces nothing per account before the first factor; instead **every** sign-in of that account that would end in a session or a token stops after the first factor: `POST /auth/password`, `POST /auth/code/verify`, `POST /auth/login` (browser) and `POST /devices` (revision 1) answer

```json
{ "type": "about:blank", "title": "…", "status": 401, "code": "two_factor_required", "detail": "…",
  "challenge_token": "…", "expires_in": 300, "methods": ["totp", "recovery_code"] }
```

The app asks for the code and sends `POST /api/v1/auth/two-factor` `{ "challenge_token", "code" }` (anonymous, no CAPTCHA). `code` is the six digits of the authenticator app (spaces allowed) or a recovery code (`abcde-fghjk`, case and dash ignored).

| Status | Meaning |
|---|---|
| 200 | What the first call would have answered, for the `client` named there: credentials for an app, a browser session for a browser |
| 201 | For a challenge from `POST /devices`: its revision 1 answer `{ "token", "device", "account" }` |
| 422 `two_factor_invalid` | Wrong or already used code; `attempts_left` in the body. Each authenticator code works once |
| 410 `two_factor_expired` | Older than `expires_in`, already used, locked after **5** wrong codes, unknown, or two-factor sign-in was turned off meanwhile. Start the sign-in again |
| 403 `account_suspended` / `access_expired` | Changed between the two steps |
| 429 `too_many_attempts` | `Retry-After`. Limits per address and per account across challenges |

- The challenge token is a bearer secret for five minutes: keep it in memory only, never in a URL or a log.
- An app that does not know this answer shows `detail` and fails like any other `401`; nothing else changes for accounts without two-factor sign-in. `two_factor` in `capabilities` says the server can ask.
- [Native authorization](#6-native-sign-in-browser-assisted) needs nothing new: the approval page needs a browser session, which already passed the second factor. Television pairing likewise ([§8](#8-television-pairing)).
- Sessions and tokens issued before two-factor sign-in was turned on stay valid; refresh is unchanged.

## 4. Identity (no profile selection)

Every account has exactly one personal identity on a server: display name, avatar, preferences, progress, history, favorites and watchlist. There is no profile creation, selection, PIN or switch. The same email on two servers is two unrelated accounts.

- `GET /api/v1/me` → `{ "account": { "id", "email", "username", "role", "membership": { "state", "access_expires_at" } }, "identity": { "display_name", "avatar", "locale", "preferred_audio_lang", "preferred_subtitle_lang", "subtitle_mode", "view_mode", "autoplay_next" }, "csrf_token"?, "device"? }` (`csrf_token` for browsers, `device` for apps). The revision 1 `profile` key is no longer returned and `/api/v1/profiles…` routes are gone (`404`).
- `PATCH /api/v1/me` updates the identity fields above.

## 5. Effective permissions

`GET /api/v1/me/permissions` → what the account may do **now**, with its sources:

```json
{ "access": { "all": false, "libraries": [3], "titles": [], "collections": [], "sources": [{ "grant_id": 5, "label": "Movies night", "scope": "library", "scope_id": 3, "expires_at": null }] },
  "limits": { "max_streams": 2, "max_devices": 5, "max_height": 1080, "transcoding": false, "download": false, "max_age": 12, "unrated": false },
  "membership": { "state": "active", "access_expires_at": null } }
```

`max_age` (added 2026-12-21, additive) is the highest age rating the account may see, 0 to 18, or null for none; `unrated` says whether titles without a known rating are allowed under it (always true without `max_age`). A title above the limit is outside the grants: lists leave it out and its own endpoints answer `404`, its episodes and files included. Title details carry `content_rating` (the label, such as `PG-13`) and `min_age` (its age, or null).

Deny by default: an account with no active grant sees nothing. Content outside the grants answers `404` (an object), or `403 forbidden` for an action the role never has (`library management`, `metadata edits`, `deletion`, `invitations`). Limits are enforced when a playback session is created: `409 stream_limit_reached`, `403 quality_not_allowed`, `403 transcoding_not_allowed`, `403 download_not_allowed`; each body names the limit and `detail` explains the choice that is unavailable. Direct Play counts as a stream; a session abandoned without reports stops counting after its idle timeout (120 seconds); several sessions of the same file by one account (a retry, a reload, a seek) count once.

## 6. Native sign-in, browser assisted

reCAPTCHA cannot run natively, so the **default for every server domain** is an approval flow with polling, bound to the app transaction by PKCE and `state`. No token ever appears in a URL and no cookie is copied.

1. App: `POST /api/v1/auth/native/start` `{ "name", "platform", "state", "code_challenge", "code_challenge_method": "S256" }` (`state` ≥ 16 characters, `code_challenge` = base64url SHA-256 of a random `code_verifier` of 43–128 characters) → `201 { "device_code", "authorization_url", "expires_in": 600, "interval": 5, "state" }`.
2. App opens `authorization_url` in the **external browser**. The user signs in there (CAPTCHA, email code or administrator password) and approves “Connect <name>” on the page, which shows name, platform and the server.
3. App polls `POST /api/v1/auth/native/token` `{ "device_code", "code_verifier" }` no faster than `interval`:

| Status | Meaning |
|---|---|
| 202 `{ "status": "authorization_pending" }` | Ask again after `interval` seconds |
| 200 | `{ "state", "credentials": <Credentials> }`. The app checks `state` equals its own. Given once |
| 400 `pkce_mismatch` | `code_verifier` does not match; the transaction is finished |
| 403 `access_denied` | Refused, or the approving account was suspended meanwhile |
| 410 `expired` | Older than 10 minutes, used, or unknown |
| 429 `too_many_attempts` | `Retry-After` |

A verified-link return path (Android App Links) is optional and only an accelerator that opens the app; it never carries a credential. The polling flow works for any self-hosted domain without `assetlinks.json`.

Password and code sign-in directly from the app (`/auth/code/*`, `/auth/password`, `/devices`) work only while the server reports `captcha: null`; otherwise they answer `400 captcha_required` and the app uses this flow.

## 7. Credentials, renewal and sessions

```json
{ "account": {…}, "identity": {…}, "device": { "id": 3, "name": "Pixel", "platform": "android", "scope": "full" },
  "access_token": "…", "access_expires_in": 3600, "refresh_token": "…" }
```

- Access token: `Authorization: Bearer`, valid **1 hour**. Refresh token: rotating, valid until used or revoked; a device unused for **90 days** is closed. There is no fixed end date for an app that stays in use.
- Browser cookie: six calendar months from sign-in, server enforced; the app and browser credentials are separate and never exchanged.
- `POST /api/v1/auth/refresh` `{ "refresh_token" }` (anonymous): `200` new `access_token`, `access_expires_in`, `refresh_token` (the old refresh token is dead). Reusing an already rotated token **after 30 seconds** is treated as theft: the device is revoked and the answer is `401 refresh_reuse_detected`. Reusing it **within 30 seconds** (a concurrent refresh) answers `409 refresh_conflict` with `Retry-After: 1`: the app must keep the newest pair and serialize refreshes. `401 invalid_refresh_token` for unknown or ended credentials, `403 account_suspended` / `access_expired`.
- Logout, revocation, suspension or access expiry end the credentials at once: the next request answers `401 unauthenticated`; the refresh answers 401/403.
- `GET /api/v1/sessions` → `{ "data": [{ "id": "d3" | "w7", "kind": "browser" | "app" | "tv", "name", "platform", "created_at", "last_used_at", "expires_at", "current" }] }`. `DELETE /api/v1/sessions/{id}` → 204 (the current session may be revoked too). `POST /api/v1/sessions/revoke-others` → `{ "revoked": n }`. `GET/DELETE /api/v1/devices` of revision 1 keep working. `POST /api/v1/auth/logout` → 204 ends the current credential.

## 8. Television pairing

Unchanged from [API](API.md#devices-and-pairing): `POST /api/v1/devices/pair`, `POST /api/v1/devices/pair/token`. The code is 8 characters (`XXXX-XXXX`), valid 10 minutes, independent of email codes. A television is approved by a **trusted, already authenticated** browser or device on `/pair`. The page and the server refuse a six-digit numeric string with `422 pairing_code_invalid` (“this is a sign-in code, not a pairing code”): an email code is never a pairing code. The approval needs a membership that is active when the television polls; suspension or expiry before the token is collected answers `403 access_denied`. A television gets `scope: "view"`.

## 9. Error codes added in revision 2

`captcha_required` (400), `captcha_failed` (403), `captcha_unavailable` (503), `device_limit_reached` (409), `mail_not_configured` (503), `invalid_code` (422), `transaction_expired` (410), `password_not_allowed` (403), `access_expired` (403), `account_suspended` (403), `invitation_not_found` (404), `refresh_conflict` (409), `refresh_reuse_detected` (401), `invalid_refresh_token` (401), `pkce_mismatch` (400), `unsupported_contract` (426), `stream_limit_reached` (409), `quality_not_allowed`, `transcoding_not_allowed`, `download_not_allowed` (403), `pairing_code_invalid` (422), and since 2026-12-21 `two_factor_required` (401), `two_factor_invalid` (422), `two_factor_expired` (410).

## 10. Android integration setup (isolated)

1. Server A: `docker compose -p pmsa -f compose.yaml up -d --build --wait` with `PMS_HTTP_PORT=7891`; server B the same with project `pmsb` and port `7892`. Each has its own volumes; they share nothing.
2. Mail: run any local SMTP capture on `127.0.0.1:1025` (for example the Mailpit container) and enter it under *Admin → Mail*; CAPTCHA may stay unconfigured on `localhost` (the server then reports `captcha: null`), or use Google's published test keys.
3. Create the administrator with `docker compose -p pmsa exec -u www-data php php spark pms:user:create admin --admin --email admin@example.test`, sign in on the web, invite `member@example.test` from *Admin → Invitations*; the code arrives in the capture service.
4. The Android emulator reaches the host as `http://10.0.2.2:7891` (cleartext allowed for debug builds only) and `…:7892`. Use the same email on both servers to check isolation.
5. Fixtures: `docs/contracts/mobile-v2/examples/*.json` (listed in `index.json`); schemas in `schemas/`.
