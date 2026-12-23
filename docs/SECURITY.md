# Security and privacy

## Threat model

Protected: media files, viewing history, accounts, the host.
Threats considered: strangers reaching the server, a member reaching what was not shared with them, leaked media URLs, malicious file names or media files, compromised dependencies.
Not addressed: DRM, a hostile administrator, physical access to the server.

Recommended exposure: LAN plus VPN (Q-01). If PMS is published to the internet, add fail2ban or equivalent and review this document first.

## Authentication

- Accounts: Shield session authentication. Argon2id hashing, minimum 10 characters, no self-registration, no password reset by email in 1.0 (reset through CLI).
- Login throttling per address (20 attempts per 5 minutes), per username and address (5) and per username from all addresses (50); a correct password clears the username counters. The shared per-username counter is skipped for an address where that username's password has worked before, so strangers cannot lock its owner out; password re-entry by a signed-in account has its own counter. IPv6 addresses count per /64 in all limits. Behind another reverse proxy set `PMS_TRUSTED_PROXIES` ([DEPLOYMENT](DEPLOYMENT.md#behind-another-reverse-proxy-aapanel-nginx-proxy-manager-plain-nginx)), or every client counts as the proxy. The same limits cover password re-entry. A signed-in account changes its own password with the current one; its other sessions and all its device tokens end and its playback grants are revoked. Counters live in the cache. The `pms_playback` cookie (random, stored only as a hash) lets sign-out end only that browser's playback.
- Session cookies: `Secure`, `HttpOnly`, `SameSite=Lax`; ID regenerated at sign-in, profile switch and privilege change; six calendar months from sign-in, enforced on the server (no sliding extension). Sessions are stored in the database; one without a signed-in user is kept for a day. Because the cookie is `Secure`, sign-in works only over HTTPS or on `localhost`.
- First administrator created by CLI (`pms:user:create <name> --admin`); the password is typed or piped, never an argument.
- Or in the browser at `/setup`, the one public page that creates an account. It exists only while the installation has no account at all (removed ones count), and needs the setup code: 64 random bits in `writable/setup.code` (mode 0600, created on first use), shown only by `php spark pms:setup:code` on the server, never on a page or in a log. Wrong codes are limited per address (20 per 5 minutes), separately from sign-in; the account is created inside one transaction that re-checks that none exists; the file is deleted and the page answers 404 as soon as an account exists. Whoever reaches the URL first cannot take the installation over.

## Devices

Apps and televisions use a token per device ([API](API.md#devices-and-pairing)); the web keeps its cookie sessions.

- Tokens are Shield access tokens: random, stored only as a SHA-256 hash, shown once, sent in `Authorization: Bearer`. They are accepted on `/api/` only, never on HTML pages. A request with a Bearer header is judged by the token alone, with no fallback to the cookie session; CSRF is not required for it, because a browser does not add the header by itself.
- A device ends after 90 days unused (`Config\AuthToken::$unusedTokenLifetime`; there is no absolute limit), on sign-out, on removal from a device list, on a password change, and when its account is disabled or deleted. A device whose request causes such an account-wide revocation ends its own token too; no API route does that (the administration API refuses one's own password, disabling and deletion). Removal and sign-out revoke that device's playback grants at once; password change and disabling revoke all grants of the account.
- Scopes: `full` (username and password from `android` or `ios`) may do what the account may do within the API; `view` (every pairing code, and any sign-in naming a TV platform) may only watch, deny by default (`Modules\Identity\Filters\ViewScope`). Watching includes browsing what the account may see (home, search, collections, titles) and taking a title off *Continue watching*.
- The platform is declared by the app. The TV restriction keeps an honest app on a television from managing the account; it is **not** a defense against someone who knows the account password and names another platform.
- Password sign-in for a token has the sign-in limits and is recorded in `auth_logins`. Failed token requests are not recorded, so that no token is ever stored in a log.
- Pairing: codes are stored hashed and expire after 10 minutes; the television's code is 256 bits, the typed one 8 of 28 characters. 10 new codes per address in 10 minutes, at most 1000 waiting, 120 polls per address per minute, 10 wrong codes per account in 5 minutes. Approval needs a signed-in browser, shows the device's name and platform, and warns before connecting; the token is `view` only and is given once. Televisions count toward a member's device limit. A device unused past the 90 days cannot be revived with its refresh token, and device tokens stop when the membership ends.
- Added and removed devices and approved or refused codes are audited (`device.added`, `device.revoked`, `device.pairing_approved`, `device.pairing_denied`). Ending by password change, disabling or disuse writes no event of its own.
- The code in `/pair?code=…` is redacted in the Nginx **access** log only. Error log lines quote the request and can still contain it (it is useless after 10 minutes, and approving it needs a sign-in).
- Backups hold no devices, pairing codes or device tokens: after a [restore](DEPLOYMENT.md#backups) apps and televisions sign in again, like browsers, so a removed device does not come back.

## Accounts, admission and sign-in (contract revision 2)

- **One identity per account.** There are no profiles and no PIN: nothing separates people inside an account, so sharing a login shares everything it may watch. Each person gets their own account.
- **Admission is by invitation only** (after the local setup creates the first administrator). A member always proves ownership of their email. An invitation never signs anyone in: only the first successful code verification accepts it (atomically rechecking expiry, revocation and the use limit) and signs in in the same step. A GET, a mail scanner's visit or issuing a code never consumes a use. A link never restores suspended access, and an existing member who accepts another invitation gets only the added grants.
- **Email codes.** Six decimal digits (leading zeros kept), valid 15 minutes, single use, at most 5 wrong guesses per transaction, resend after 60 s (a resend invalidates the previous code). Only a keyed hash (HMAC derived from the server's encryption key) is stored. Requests are rate-limited per address and transaction, and per recipient: 8 an hour from one source and 24 an hour in all. Only plain addresses are accepted (no quotes, commas, brackets or spaces), and the mail is sent after the response, so its timing does not show which addresses have accounts. The answer to "send a code" is the same for any well-formed address, so accounts cannot be enumerated; mail goes only to eligible addresses. Transaction ids live in the server session, never in a URL.
- **Passwords** exist only for administrators, who choose a password or a code at each login. A member's password is random and unknown.
- **reCAPTCHA** (optional, per server) protects login: verified on the server, fails closed when Google cannot be reached (`captcha_unavailable`), no silent bypass. The widget's hosts are added to the Content-Security-Policy only on pages that show it.
- **Mail and CAPTCHA outages** never lock the owner out: `pms:admin:recovery <username>` run on the host prints a one-time 15-minute sign-in address (stored as a hash, single use). It is not reachable without access to the host.
- **Sessions.** A browser login lasts six calendar months from sign-in, enforced on the server (`web_sessions`), and ends earlier at logout, revocation, suspension or the end of access. Apps hold a one-hour access token plus a rotating refresh token; presenting a spent refresh token after a 30 s grace revokes the device. Browser and app credentials are separate. A TV is connected only by explicit approval on a trusted signed-in device; the approval page of an app sign-in shows the requester's address and how long ago it asked; an email code is never a pairing code (`pairing_code_invalid`).
- **Servers are independent.** No central account, relay or broker; credentials and trust are never transferred between servers. The web server list is only shortcuts kept in the browser; the server never proxies another server.
- **Secrets.** SMTP password and CAPTCHA secret are stored encrypted with the instance key, never shown again and never logged; failures are logged by category only.

### Two-factor sign-in

ACC-03, since 2026-12-21. Administrators may add an authenticator app; members cannot in this version (they sign in with email codes; `Identity.twoFactorRoles` is the one place to change that).

- **TOTP** per RFC 6238: HMAC-SHA-1, 6 digits, 30-second steps, one step of clock difference either way. The last accepted step is stored and a code of that step or an earlier one is refused, so each code works once, also in a race (one conditional update). The secret is 160 random bits, sealed with the installation key; it is shown (QR code, base32 key, `otpauth:` link) only while the enrolment waits for its first code, on a `no-store` page, for at most 15 minutes.
- **Turning it on** needs a correct code of the new secret and the account password. **Renewing recovery codes and turning it off** need the password. These always ask for the password, also where `identity.askPasswordAgain` is off: they decide how the account signs in. The password is counted like every re-entry (`invalid_password`, then `too_many_attempts`).
- **Recovery codes**: 10 per account, 10 characters from 31 unambiguous ones (about 49 bits each), shown once in the answer to the form (`no-store`), stored only as an HMAC under a key derived from `encryption.key` (as sign-in codes), each usable once; new ones replace all.
- **Where it applies.** `AccessLogin::complete()` is the one place that turns a proven first factor into a browser session, app credentials or a revision 1 device token; for an account with two-factor sign-in it opens a challenge instead and refuses with `two_factor_required`. Only `completeTwoFactor()` opens anything after it, for the client named in the first step. That covers: `/login/password`, `/login/code` (also accepting an invitation), `/recover/{token}` (host recovery replaces mail and the CAPTCHA, not the second factor), `POST /api/v1/auth/password`, `/auth/code/verify`, `/auth/login` and `POST /api/v1/devices`. Native authorization (`/app-signin`) and television pairing (`/pair`) issue credentials only after approval in a signed-in browser, which already passed the second factor; `/setup` creates a new account, which has none. Refresh tokens, sessions and device tokens issued before it was turned on stay valid; ending them is *Sign out everywhere else*.
- **Challenges**: a 256-bit token, kept by the browser's server-side session or held by the app, stored as a keyed hash; 5 minutes; locked after 5 wrong codes (counted atomically before the code is checked); `two_factor_expired` after that, after use, or when two-factor sign-in was turned off meanwhile. Codes are limited to 20 per address (IPv6 /64) and 10 per account from all addresses in 5 minutes, so new challenges (each needing the first factor again) buy no more guesses. Suspension or the end of access between the two steps is checked again. `POST /api/v1/auth/two-factor` opens a cookie session for a browser challenge, so a browser must post JSON to it (CSRF rule above).
- **Lost phone**: a recovery code; or another administrator turns it off on the account's page (password, `two_factor.disabled` with `by: admin`); or the operator runs `php spark pms:2fa:disable <username or email>` (`by: cli`). An administrator turns off their own only on their account page.
- **Audit**: `two_factor.enabled`, `two_factor.passed` (with `method`: `totp` or `recovery_code`), `two_factor.locked`, `two_factor.recovery_codes_renewed`, `two_factor.disabled` (account and who). Never a code, secret or challenge token, in the audit or a log.
- Not covered: phishing in real time (a TOTP code typed into a fake page can be relayed within its 30 seconds), WebAuthn or passkeys, and anyone who can read both the database and `encryption.key`.

## Authorization

- Deny by default: a global filter requires authentication; exceptions are listed explicitly in `app/Config/Filters.php`: `ping`, `stream/*` (grant token), `artwork/*` ([signed address](#signed-picture-addresses)), the sign-in page, `setup` (closed once an account exists, see above) and `api/v1/auth/login`, and, by method and path in `Modules\Identity\Filters\DeviceRoutes`: `GET api/v1/server`, `POST api/v1/devices`, `POST api/v1/devices/pair`, `POST api/v1/devices/pair/token`, `POST api/v1/auth/two-factor` (its challenge token is the credential), `POST api/v1/integrations/scan` (checks its own [integration key](#integration-key)) and `OPTIONS api/*` (CORS preflight). Static files are served by Nginx. On a development machine only, `POST login/dev/admin` and `POST login/dev/guest` sign in at once (falling under the sign-in pages' exception): the route is registered only when `CI_ENVIRONMENT` is `development`, and each request must also name this machine as its host (`localhost`, `127.0.0.1`, `::1` or a `.localhost` name) and come from a loopback or private address; anything else gets `404`. Production sets `CI_ENVIRONMENT=production` (`compose.prod.yaml`, `compose.image.yaml`), so neither the route nor the buttons exist there (`Modules\Access\Services\DevSignIn`). CSRF is skipped only for `ping`, `stream/*`, `artwork/*`, those `DeviceRoutes` and requests signed with a device token.
- Admin routes require the `admin` role; destructive actions require recent password confirmation, and so do creating and resending an invitation.
- Catalog corrections (`/admin/review`, `/admin/titles/…`, `/admin/files/…`) are administrator only, change catalog rows only (no media file), can be undone and are recorded as `catalog.corrected` audit events; they therefore ask for no password again.
- Every object lookup is scoped to the active profile or role (no trusting IDs).
- **Administrators can read every member's watch history** (*Administration > Viewing*: who watched what and when, read-only), because they run the server and answer for it. Members are told so on their own history page. Nobody else can.
- Notifications (the header bell) are stored once for the server and filtered when they are read: a new movie or episode is listed and counted only for an account that may see it at that moment (a grant taken back hides it at once), a newer version only for administrators. Marking read names notification ids; one the account does not hear of changes nothing it can see. Read state is per account.
- **Age limits** (PRO-05, since 2026-12-21). A member's highest age rating narrows what the grants give; it is decided in the same two places as library access, never page by page: `Catalog`'s `VisibleScope` (the scope list every list, search, count, collection and `visibleIds()` statement uses carries the limit, and `Catalog::find()` and `contexts()` check it) and `Library`'s `PlayableFiles` (asked on every playback request and every `/stream` request, through the `FileGate` that `Catalog` registers: a file plays only if every movie or show it shows is allowed). A title above the limit answers like one that does not exist (`404`), its seasons, episodes, pictures and files included; the file list of a library leaves its files out, and the member's statistics do not name it. Titles without a rating are allowed unless the administrator turns that off; a file linked to no title counts as unrated, and with no `FileGate` registered a limited member plays nothing. Administrators are never limited, also with a value stored for them; notifications to ntfy and webhooks are an administrator's and are not limited. An age that is not one of those offered is refused, never read as "no limit". The limit is only as good as the ratings: TMDB's data, its country's labels and corrections by hand; an unrated title is the administrator's choice. Suggestions are titles the server does not have, outside `VisibleScope`: `Discovery`'s `AgeGate` checks them on the pages, buttons and covers of *Discover*, and one TMDB was not asked about yet is refused, never taken for unrated.
- Watch data is read and changed only for the profile in the session, and only for titles of libraries the account may see. Progress reports carry no cookie: the grant names the profile and the file, and the whole playback permission is checked first. The holder of a token may also end its own session with a last report.

### Administration

- Everything under `/admin` needs the `admin` role and a selected profile.
- **The password asked again is off by default** (since 2026-12-18): being signed in is enough for everything below that says it needs the password again, and the forms show no password field. An installation turns it back on with `identity.askPasswordAgain = true` in `.env`; the tests run with it on, so the rules below stay checked. With it off, a browser left signed in can change settings, invitations, access and accounts without anyone knowing the password.
- Creating, changing, disabling and deleting accounts, removing a PIN, a device or a profile of an account, and saving or restoring settings need the password again. An account removes its own devices without it, since that only takes access away. Stopping a stream, retrying or cancelling a job and asking for a health check do not: they lose no data. All of these are audited.
- Administrators cannot change their own role, or disable or delete their own account. Changes of rights take turns under a database lock, and the one acting must still be an administrator, so two cannot remove each other.
- A new password or disabling an account ends its sign-ins on every device (at their next request) and revokes its playback grants. Making an administrator a member disables its libraries that hold folders not given to it. An account that owns libraries cannot be deleted.
- Settings cover playback limits only. Paths, programs and secrets are read from the server configuration and cannot be changed from the web.
- The Health page runs no program; it reads what the worker recorded.
- The same actions exist as JSON ([API](API.md#administration-api-apiv1admin-admin)) for the browser (CSRF) and for `full` devices; a `view` device gets `403 forbidden` on every one of them and on the library routes. The role, the selected profile, the audit events and the places that need the password are those of the pages. The confirmation is `POST /api/v1/auth/confirm`, valid 15 minutes for that device or browser session; no route takes the acting account's password in its body. One's own password cannot be set through it (`403 own_account`). A body that replaces sharing, casting or conversion settings must be complete, and only a JSON `true` deletes a folder's catalog entries.

### Integration key

- `POST /api/v1/integrations/scan` (ADM-08) is anonymous for the filters and authenticates itself: one integration key, made by an administrator on *Admin → Integrations* (password asked again, audited as `integrations.key_created` / `integrations.key_revoked`, never with the key). A new key replaces the old one; revoking leaves none, and then every call is refused.
- The key (`pms_` and 32 random bytes) is shown once, in the answer to the form that made it, which is `no-store`. Only an HMAC of it under a key derived from `encryption.key` is stored (as for sign-in codes), so a copy of the database does not give it away; calls are compared in constant time.
- It is accepted in `X-Api-Key` or as the Basic authentication password, never in the address: any query string is refused, so a key put there by mistake shows up as an error instead of working while it sits in access logs. Wrong keys are limited to 10 per address (IPv6 /64) in 10 minutes; then the address is refused (`429`) whatever it sends.
- What the key allows is only to queue incremental scans of enabled libraries. It reads no catalog data and answers only library ids; the scan itself never writes under a media root.

### Notification targets

- *Admin → Integrations* adds at most 10 ntfy topics or webhooks (ADM-09); adding and removing ask for the password again and are audited (`integrations.target_added` with kind, host and events, `integrations.target_removed`). *Send a test* does not, since it changes nothing.
- Addresses must be `http` or `https` with a host and without a user name, password, `@` or fragment, at most 500 bytes. Any host is allowed, local ones included (ntfy often runs at home): the administrator chooses where the server's own news goes. Redirects are not followed.
- The address, topic, ntfy token and webhook secret are sealed together with the installation key (a webhook address of Discord or Slack is itself a secret); only the host stays readable, to name the target. None of them is shown again, put back into a refused form, logged or audited. Job errors say `HTTP <status>` or `unreachable`, never the address.
- Messages are sent only by the worker (`deliver_notification`, 10 s timeout, 5 s to connect), never while a page is answered; a 4xx other than 408 or 429 fails the job at once, anything else is retried with the queue's delays (3 attempts).
- A webhook with a secret carries `X-PMS-Signature: sha256=<hex HMAC-SHA256 of the raw body>`; the receiver should compare it in constant time. There is no timestamp in the signature, so a receiver that must refuse replays has to keep what it has seen.
- What a message may carry: titles, years, kinds, season and episode numbers, the text of a title request, a version number, and links to this server, which still need a sign-in. Never an account, a watch or who made a request.

### Watch history import

- *Admin → Import* (ADM-10) asks for the password again to connect and to import; connecting, starting, finishing and cancelling are audited (`import.connect` with source and host, `import.started` and `import.finished` with counts only, `import.cancelled`). Members get `403`.
- The address must be `http` or `https` with a host and without a user name, password, `@`, query or fragment. Any host is allowed, local ones included: the administrator names their own old server. Only the worker connects (`watch_import` jobs), with a 30 s timeout, 5 s to connect, no redirects and at most 64 MB per answer; PHP-FPM never does.
- The key travels in a header (`Authorization: MediaBrowser Token="…"` for Jellyfin, `X-Emby-Token` for Emby, `X-Plex-Token` for Plex), never in an address. It is sealed with the address in the run's row, never in a job's payload, a note, an error, a log or the audit log, never shown again or put back into a refused form, and removed when the import ends, a step fails, the run is cancelled, or an hour after the last step (hourly job). Errors say `HTTP <status>`, `unreachable` or `invalid answer`.
- What is written goes through `Activity` for the mapped account only, limited to the titles that account may see; nothing is lowered and nothing is deleted.

### Libraries

- Every request about libraries from the web or the API goes through `LibraryAccess` (seeing and changing libraries), `LibrarySharing` (who else sees one), `FolderGrants` (folders an administrator gives an account) or `FolderAccess` (which folders an account may use, and the folder picker); `LibraryService` trusts its caller (command line, jobs).
- An account sees its own libraries and enabled ones shared with it. Another account's library answers `404`; a change to one that is only shared answers `403`. Administrators see and manage all.
- An account that is not an administrator uses only folders given to it. Paths are resolved, links included, before they are compared, and outside the given folders the answer does not reveal whether something exists; that includes everything below a link that leaves them. Paths over 4096 bytes and folder names that are not valid UTF-8 are refused. An administrator working on such a library is bound by the owner's folders.
- The scanner follows links that stay inside the media root. A link placed *inside* a given folder that points elsewhere in the same root is therefore scanned with it: only people with write access to the media can create one.
- The folder picker lists directory names only, so PHP-FPM needs read access to the media roots. A root PHP may not or cannot read is reported on the page, by cause and without its path.
- Sharing, deleting a library, purging missing entries, removing a folder together with its entries, and giving or taking away folders need the password again. These and other changes of folders are audited.
- Catalog lists and title pages hold only titles of libraries visible to the account and the movies and shows its grants of single movies, series and collections give (PRO-04); any other title, season or episode answers `404`. They show file names, never folders. Such grants do not open the library itself: its page and file list answer `404`, since they name every file in it.
- To share, an owner sees the names of the other accounts.
- Folders may not overlap between libraries, so two accounts given the same folder cannot both build a library on it; share the library instead.

## Playback authorization

See [STREAMING §4](STREAMING.md#4-playback-authorization): who gets a grant, what is checked on every request, and what happens when sharing, a library or a folder changes. Additionally:

- A session is created only by a signed-in account with a selected profile, for a file in a library it may see and that is enabled, or one of which every movie and show it plays is given by the account's grants of single movies, series and collections (a series grant covers its seasons and episodes, a collection grant its movies; a file linked to no title or to one title outside the grants is not given). Anything else answers `404`, and the session endpoints answer only to the profile that created the session.
- Grants are bearer tokens: whoever holds the URL plays that one file until the grant ends, without signing in.

- Tokens are bearer secrets: HTTPS only, hashed at rest, redacted from Nginx and application logs, `Referrer-Policy: no-referrer`, `Cache-Control: private, no-store` on playlists.
- Nginx file locations are `internal`; media roots and cache are never directly addressable.
- Nginx error log lines quote the request, so the error log is discarded for `/stream/`, `/artwork/` and internal file locations. Diagnose those through access log status codes and the application log.
- The application log handler strips tokens and signed picture addresses, and the debug toolbar skips `/stream/` and `/artwork/`. Production PHP sets `zend.exception_ignore_args = On`.
- Revocation does not cut a response already in progress (see [STREAMING §4](STREAMING.md#4-playback-authorization)).
- `/stream`, `/artwork/` and `/api/` allow cross-origin requests without credentials, so a browser neither sends the cookie nor shows the answer to a request that had one; no other route sends CORS headers. Nginx adds the header to file deliveries only when the request came to `/stream/` or `/artwork/`, so signed-in deliveries such as `/images/` carry none.
- Casting is off by default and switched on by an administrator (password confirmation, audit record); switching it off revokes the cast grants. A cast session needs the same sign-in, profile and library access as any other.
- Video conversion is off by default and switched on by an administrator (password confirmation, audit record); switching it off revokes the sessions that convert video. One runs at a time, so a member cannot occupy the CPU with more. Picture subtitle files are untrusted input like the video: they must resolve inside a media root (also the `.sub` of a VobSub index), FFmpeg's demuxer is named from the stored format and only the `file` protocol is allowed. Hardware conversion hands the container a graphics device and its kernel driver: do it only for a host you accept that on.
- The Cast device has no cookie: media, subtitles and the title's poster are authorized by the grant alone, with the full permission check of every request. The grant address travels to Google's sender and receiver code and the device; it opens that one file until the grant ends.

## Signed picture addresses

An app cannot send its token with an image request, so the API gives it `/artwork/{value}` addresses that are served without a sign-in.

- The value names one picture, one account and an expiry, with an HMAC-SHA256 over the three under `encryption.key`, compared in constant time. Changing any part, or signing without the key, gives `404`. Without a key no address is made and none is served.
- The expiry is rounded to a day boundary (UTC) 24 to 48 hours ahead, so the address is the same all day and the app can keep the picture. A browser or proxy copy is private and does not outlive the address.
- The signature is not the permission: every request asks again whether the account exists, is not disabled or suspended (administrators included) and may see the title or collection, with the administrator role as it is now. Every refusal is the same `404`.
- It is a bearer secret for that one picture. Whoever holds the address sees it until it expires, also after a password change, a sign-out or the removal of the device that was given it, as long as the account may see the picture. It gives nothing else: no other picture, no media and no data.
- Administrator recovery and invitation links are redacted from the Nginx access log and left out of its error log.
- The Nginx access log and the application log leave out everything from `pmsa_` on, and the error log is discarded for `/artwork/`.

## Web hardening

- CSRF protection on all cookie-authenticated unsafe requests, and on `auth/code/verify`, `auth/password` and `auth/two-factor` when a browser posts anything but JSON to them.
- Output escaping with `esc()`; no unescaped metadata or file names; DOM updates with `textContent`.
- Content Security Policy: this origin only, without inline scripts or styles. Exceptions: `data:` images (Bootstrap's stylesheet) and `blob:` media and workers (hls.js). While casting is enabled and a television could reach the server, the player page alone also allows scripts from three folders of `www.gstatic.com` (`/cv/js/sender/v1/`, `/cast/sdk/libs/sender/`, `/eureka/clank/`, which Google's sender loads from) and, by hash, the one `<style>` element of the Cast button. The sender also tries two browser-extension addresses, which the policy does not list. A receiver page (not built) will have its own policy.
- WebAssembly (2026-12-21, PLY-16): styled ASS/SSA subtitles run libass compiled to WebAssembly (JASSUB). Compiling WebAssembly needs `'wasm-unsafe-eval'` in `script-src`; it is added on the player page alone (JASSUB checks for WebAssembly there) and, in the Nginx fallback policy, on the static files under `/assets/vendor/jassub/` alone, because a worker runs under the policy delivered with its own script and JASSUB's worker compiles libass. `'wasm-unsafe-eval'` allows compiling WebAssembly only; it does not allow `eval()` or `new Function()`, and `'unsafe-eval'` is never sent. The scripts and the `.wasm` files are from this origin, vendored and listed in NOTICE.md; the worker is a same-origin module, which `worker-src 'self'` already covers. The subtitle text it parses comes through a playback grant from the server's own cache. Font queries are off: no Local Font Access prompt, no request to Google Fonts.
- PHP sends the policy (`app/Config/ContentSecurityPolicy.php`; a page widens it through the response). Responses without it (static files, error pages, files delivered by Nginx) get a fallback from `deploy/nginx/pms-http.conf`, never both. In debug mode CodeIgniter adds nonces for its own tools; its detailed error page appears unstyled.
- The all-in-one image can terminate TLS itself with Caddy (`PMS_TLS_DOMAIN`): Nginx then listens on the loopback only, takes the client address from Caddy's `X-Forwarded-For` (set_real_ip_from 127.0.0.1, so a client cannot spoof it), and Caddy adds HSTS. The configuration is generated from the environment by `docker/aio/tls-config.sh`, which accepts only a plain host name, an e-mail address and plain absolute file paths. Caddy's admin API is off.
- Nginx adds `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, the noindex header and, over TLS only, `Strict-Transport-Security: max-age=31536000` (no `includeSubDomains`). `frame-ancestors 'none'` is part of both policies.
- Query builder or bound parameters only.
- Avatar uploads: size and type limits, re-encoded, random names, served from outside the web root.

## Public demo

An installation that anyone may sign in to, switched on only by `PMS_DEMO` in the environment (off by default; with it off nothing here applies). Design: [public demo](superpowers/specs/2026-12-23-public-demo-design.md).

- The account is an administrator `demo` with a published password, without two-factor sign-in. The per-username sign-in limit does not apply to it; the per-address limit does (60 per 5 minutes). Wrong pairing codes are counted by network address instead of by account, and pairing starts are also limited per IPv6 /48 (30 per 10 minutes).
- A global filter refuses every method except `GET`, `HEAD` and `OPTIONS`, so a new route is refused by default. The exceptions: sign-in and sign-out, starting, seeking and ending playback, the progress report (accepted, nothing saved), and connecting a television by pairing code, which may then only watch and remove itself. A few `GET`s that list the disk or call TMDB are refused too.
- Direct Play only: no visitor can start a stream, so none makes FFmpeg remux or convert audio or video, or fills the HLS cache. The exception is a text subtitle that is not converted yet: a worker converts it once and caches it; a failed conversion is not tried again.
- Viewing a page queues no job, calls no outside service and writes nothing for it: covers of TMDB records are served only when already cached, and the schedule enqueues only jobs that stay on the machine (`Config\Jobs::$demoTypes`). Server resources, sizes, health details, error texts, sessions, devices, streams and visitor addresses are not shown.
- Isolation ([`deploy/demo/`](../deploy/demo/README.md)): its own Compose project, volumes and network; the only host folder is the demo media, read only; CPU, memory and process limits, `no-new-privileges`; no IPv6; DNS pointing nowhere; a firewall under which the container answers requests and opens no connection to the internet, the local network or the host, and the container starts at boot only once those rules are in place; a reverse proxy with request, connection and speed limits that replaces `X-Forwarded-For`.
- Seeding happens with demo mode off and the site open to the owner's address only; the TMDB token is removed before the demo is public.
- Remaining risk: a flaw that escapes the container, or heavy traffic, affects the host server.

## Subtitles from the internet

- Only the CLI worker makes the requests (`search_subtitles`, `download_subtitle`); PHP-FPM only queues jobs. The keys (`pms.subdlApiKey`, `pms.subsroApiKey`) are server secrets like the TMDB token: never in the repository, a log, an exception message, an API answer or a page.
- SSRF: the client accepts `https` to `api.subdl.com`, `dl.subdl.com` and `api.subs.ro` only (no port, user information or redirect); a SubDL download path must match `/subtitle/<id>.zip` and a Subs.ro one is a number; clients choose a result by id and never supply an address.
- Access: the search, its results and a download's state need a selected profile and the right to play that file; others get `404`. The hourly caps on provider requests are global, so one profile cannot use up the quota alone.
- Content is untrusted: size limits at transfer, archive and store; ZIP entries are never written by name; stored by content hash outside every media root; decoded and cleaned by the converter before the browser sees it as WebVTT; provider text is shown with `textContent`.
- Tests: `modules/Subtitles/Tests` (authorization, archive and store limits, address rules, provider parsing, the jobs, delivery).

## Files and processes

- Media is mounted read-only in Docker; in production the application user has read permission only.
- Folder paths are resolved with `realpath` and must stay inside an allow-listed root; symlinks leaving the root are rejected.
- External binaries are invoked with argument arrays, never through a shell; input paths cannot be interpreted as options or protocols; FFmpeg protocol use is restricted to local files.
- Media files are untrusted input: keep FFmpeg patched, run workers unprivileged, apply timeouts and memory limits.
- PHP-FPM does not execute external processes.
- NFO files next to media (REC-08) are untrusted XML, read only by the scan worker and never written: at most 1 MB is read (a larger file is not parsed); a file that declares a document type or an entity (`<!DOCTYPE`, `<!ENTITY`) is refused before parsing, so no entity is expanded (billion laughs) and none is loaded (XXE); SimpleXML runs with `LIBXML_NONET` and without `LIBXML_NOENT` or `LIBXML_DTDLOAD`, with libxml errors kept internal. Only the record addresses of TMDB, IMDb and TheTVDB are read from a URL NFO and none is ever requested; ids are checked by pattern and range, texts trimmed and cut to size (title 500, plot 4000, content rating 1000 characters), and everything is shown escaped. Tests: `NfoParserTest` (an external entity pointing at a local file and a remote document type, billion laughs, oversize, broken XML).

## Secrets

- `.env` outside version control; `.env.example` holds placeholders only.
- TMDB credentials stay server side. Since 2026-12-09 an administrator may type the token on *Admin → Setup* (CSRF; no password confirmation, by the owner's decision of 2026-12-11): it is checked with TMDB, stored in the settings table encrypted with the installation key, never written to a page, log or audit record; a token in `.env` takes precedence.
- Encryption key generated per installation; file permissions `600`/`640`.
- Backups hold password and PIN hashes, history and `.env`: unencrypted, owner-only, never under a media root or the application directory. Restores omit sessions and playback grants ([DEPLOYMENT](DEPLOYMENT.md#backups)).

## Privacy and indexing

- `X-Robots-Tag: noindex, nofollow, noarchive` on every response, a `Disallow: /` `robots.txt`, and nothing public to index.
- No telemetry, analytics, remote fonts or CDNs.
- Artwork is downloaded by the worker, without the TMDB token, accepted only as JPEG or PNG up to 10 MB, and served to signed-in profiles, or to the holder of a [signed address](#signed-picture-addresses) of an account, that may see the title. Browsers never contact TMDB.
- Outbound: TMDB API and image server (server side, reveals titles searched; since *Discover*, also titles a profile liked, wants or, under an age limit, may be suggested that the server does not have, and the people a profile watches most, by their public TMDB ids) and Google (Cast SDK in the browser and the Cast device itself, only if casting is enabled), the ntfy servers and webhooks an administrator adds ([below](#notification-targets)), and the Jellyfin, Emby or Plex server an administrator imports watch history from, only while the import runs ([below](#watch-history-import)).
- Watch history can be cleared per profile.
- What is stored, what leaves the server and a notice administrators can give their members: [PRIVACY](PRIVACY.md).

## Logging and audit

Record sign-ins, failures, PIN lockouts, two-factor changes and lockouts, administrator changes and grant revocations. Never log passwords, PINs, tokens, API keys, authenticator or recovery codes, or two-factor secrets. The integration key, notification secrets and the keys of watch history imports are never logged or audited; job errors name an HTTP status or `unreachable`, never an address.

## Dependencies

Lock files committed; `composer audit` and Python dependency audit in CI; license table maintained in [ARCHITECTURE](ARCHITECTURE.md#5-technology-and-licensing).

## Required tests

Anonymous access denied everywhere; per-account isolation, grant scopes and limits, age limits on every page, endpoint and stream (`AgeLimitTest`, `AgeLimitFormTest`), invitation races, email-code boundaries; two-factor sign-in on every sign-in path, code reuse, lockout and limits (`TwoFactorTest`, `TotpTest`); grant expiry, revocation and cross-file misuse; path traversal and symlink escape; admin-only routes; library ownership, sharing and folder access; CSRF; token and cookie never mixed, view scope refusals, device revocation and pairing limits.
