# Public demo Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An opt-in read-only demo mode, a content set of free short films and an isolated deployment at `demo.personal-media.com`.

**Architecture:** `pms.demo` switches on a global before-filter that applies one pure rule table (deny every unsafe method except sign-in, sign-out and playback; refuse a few GETs). Small `Demo::on()` checks keep viewed pages from queueing work, hide host data and limit playback to Direct Play. Content and deployment are scripts and a second Compose project under `deploy/demo/`.

**Tech Stack:** PHP 8.4, CodeIgniter 4, SQLite, PHPUnit, vanilla ES modules, Docker Compose, Nginx, iptables, Python 3 (content script, run inside the image).

**Spec:** `docs/superpowers/specs/2026-12-23-public-demo-design.md` (approved 2026-12-23). Read it before any task.

## Global Constraints

- Switch: `PMS_DEMO=1`, off by default, never changeable from the web. With it off, behavior is unchanged.
- Demo account: administrator `demo`, password from `PMS_DEMO_PASSWORD`, no two-factor.
- Refusal: HTML redirects back with a flash message; `api/` and `stream/` get `403` problem JSON with code `demo_mode`.
- Message `en`: "This is a public demo, so changes are turned off. It works once you install it on your own server." `ro`: "Acesta este un demo public, așa că modificările sunt oprite. Funcționează după ce instalezi aplicația pe serverul tău."
- `declare(strict_types=1)`, PSR-12, typed properties and returns; all visible text through `lang()` in `en` and `ro` (`tests/feature/UiStringsTest.php` passes).
- No new Composer or npm dependency, no CDN, no build step.
- The repository is public: no server address, panel address, other service names or real domain other than `demo.personal-media.com` in any committed file.
- Commit only the task's files, by path; never `git commit -a`.
- Tests run in the container: `docker compose exec php vendor/bin/phpunit <path>`.

## Review Focus

1. **A method-spoofed or oddly written request** (`_method=DELETE` on a POST, trailing slash, upper case, `index.php/` prefix): refused like the plain form. Test in Task 1.
2. **A new route added later**: refused by default in demo mode. Test in Task 2 walks the route table.
3. **A client that claims it cannot play MP4**: gets a refusal, no FFmpeg process. Test in Task 4.
4. **Twenty strangers typing wrong passwords for `demo`**: a new visitor still gets in. Test in Task 3.
5. **An expired CSRF token on the sign-in page left open overnight**: the visitor is sent back to the filled form, not locked out. Test in Task 3.

---

### Task 1: Switch and rule table

**Files:**
- Modify: `app/Config/Pms.php`, `docker/aio/entrypoint.sh`
- Create: `app/Support/Demo.php`, `app/Support/DemoRules.php`
- Test: `tests/unit/DemoRulesTest.php`

**Interfaces — Produces:**
- `Config\Pms::$demo` (`bool`, false), `Config\Pms::$demoPassword` (`string`, '').
- `App\Support\Demo::on(): bool`, `Demo::USERNAME = 'demo'`.
- `App\Support\DemoRules::refuses(string $method, string $path, array $query = []): bool` (pure).

- [ ] **Step 1: Write the failing test** — data-driven over `DemoRules::refuses`:

```php
$allowed = [
    ['GET', 'movies'], ['HEAD', 'stream/abc/file'], ['OPTIONS', 'api/v1/devices'],
    ['POST', 'login/password'], ['POST', 'logout'], ['POST', 'api/v1/playback'],
    ['POST', 'api/v1/playback/abc/seek'], ['DELETE', 'api/v1/playback/abc'], ['POST', 'stream/abc/progress'],
    ['GET', 'admin/titles/5/match'],
];
$refused = [
    ['POST', 'login'], ['POST', 'login/two-factor'], ['POST', 'libraries/scan-all'], ['PATCH', 'api/v1/me'],
    ['POST', 'api/v1/devices'], ['POST', 'api/v1/auth/password'], ['POST', 'setup'], ['PUT', 'api/v1/parties/x'],
    ['DELETE', 'api/v1/sessions/1'], ['POST', 'LOGOUT/x'], ['DELETE', 'logout'], ['PROPFIND', 'movies'],
    ['GET', 'admin/titles/5/match', ['q' => 'x']], ['GET', 'api/v1/admin/titles/5/search'],
    ['GET', 'libraries/new'], ['GET', 'libraries/3/folders/new'], ['GET', 'api/v1/libraries/browse'],
    ['GET', 'admin/server'], ['GET', 'admin/health'], ['GET', 'admin/storage'], ['GET', 'admin/streams'],
    ['GET', 'admin/jobs'], ['GET', 'admin/jobs/status'], ['GET', 'admin/import/1/not-found'],
    ['GET', 'admin/playback-check/1'], ['GET', 'api/v1/sessions'], ['GET', 'api/v1/devices'],
    ['GET', 'api/v1/admin/jobs'], ['GET', 'api/v1/admin/scans'], ['GET', 'api/v1/admin/activity'],
    ['GET', 'api/v1/admin/health'], ['GET', 'api/v1/admin/playback-sessions'], ['GET', 'api/v1/admin/overview'],
    ['get', '/Admin/Server/'], ['GET', 'index.php/admin/server'],
];
```

Method and path are compared case-insensitively, with slashes trimmed and a leading `index.php/` removed. Run `tests/unit/DemoRulesTest.php`; expect failure (class missing).

- [ ] **Step 2: Implement** `DemoRules` as two constant regex lists (allowed unsafe `METHOD path`, refused GET paths; `match` only when `q` is non-empty), `Demo::on()` reading `config(Pms::class)->demo`, and in `entrypoint.sh` next to the `PMS_TMDB_TOKEN` line: `PMS_DEMO` of `true|1|yes` exports `pms_demo=true`; non-empty `PMS_DEMO_PASSWORD` exports `pms_demoPassword`.
- [ ] **Step 3: Run the test**, expect pass.
- [ ] **Step 4: Commit** `Demo mode: switch and rules`.

### Task 2: The filter and the message

**Files:**
- Create: `app/Filters/DemoGuard.php`, `app/Views/components/demo_hidden.php`, `modules/Access/Tests/Support/DemoTestCase.php`, `modules/Access/Tests/DemoGuardTest.php`
- Modify: `app/Config/Filters.php` (alias `demo`, in `globals.before` directly after `locale`, **no `except`**), `app/Language/en/App.php`, `app/Language/ro/App.php` (`demo.refused`, `demo.hidden`)

**Interfaces:**
- Consumes: `Demo::on()`, `DemoRules::refuses()`.
- Produces: `DemoTestCase extends AccessTestCase` with `demo(bool $on = true): void` (sets `config(Pms::class)->demo`, reset in `tearDown`) and `demoAdmin(): User` (`admin('demo', 'demo@example.test')`). Lang keys `App.demo.refused`, `App.demo.hidden`.

- [ ] **Step 1: Write the failing tests** (follow the request helpers of `DevSignInTest`):
  - `testEveryUnsafeRouteOutsideTheAllowListIsRefused`: for each of POST, PUT, PATCH, DELETE, every route of `service('routes')->getRoutes($verb)`, with placeholders replaced by `1`, is refused by `DemoRules` unless it is in an explicit list of the five allowed patterns. A new allowed route fails the test.
  - `testAPostRedirectsBackWithTheMessage`: signed in as `demo`, `POST libraries/scan-all` → redirect, `session('error')` equals the `en` message, no job queued.
  - `testAnApiWriteIsAProblem`: `PATCH api/v1/me` → 403, `code` = `demo_mode`.
  - `testAnonymousAndTokenRoutesAreRefused`: `POST api/v1/devices`, `POST api/v1/auth/password`, `POST api/v1/integrations/scan` → 403.
  - `testMethodSpoofingDoesNotPass`: `POST logout` with `_method=DELETE` → refused.
  - `testAHiddenPageShowsTheNotice`: `GET admin/server` → 403, body contains `App.demo.hidden`, no byte count.
  - `testWithDemoOffNothingChanges`: with `demo(false)`, `POST libraries/scan-all` is not refused.
- [ ] **Step 2: Run** `modules/Access/Tests/DemoGuardTest.php`; expect failures.
- [ ] **Step 3: Implement** `DemoGuard::before()`. Use `$request->getMethod()` (after spoofing). Refused: `api/` path → `Problem::response(403, 'demo_mode', ...)`; `stream/` → the same plus `Access-Control-Allow-Origin: *`, without touching the session; `Accept: application/json` elsewhere → the problem; GET/HEAD → 403 with the `demo_hidden` view; otherwise `redirect()->back()->with('error', ...)->withCookies()`.
- [ ] **Step 4: Run** the new test, then `--testsuite Fast`; expect pass.
- [ ] **Step 5: Commit** `Demo mode: refuse changes`.

### Task 3: Sign-in

**Files:**
- Modify: `modules/Access/Controllers/LoginController.php`, `modules/Access/Views/password.php`, `modules/Identity/Services/AttemptThrottle.php`
- Test: `modules/Access/Tests/DemoSignInTest.php`

**Interfaces — Consumes:** `DemoTestCase`, `Demo::USERNAME`, `Pms::$demoPassword`.

- [ ] **Step 1: Write the failing tests:**
  - `GET login` in demo mode redirects to `/login/password`.
  - `GET login/password` contains `value="demo"` and the configured password as the password field's value, and no link to email codes; with demo off the password field has no `value`.
  - `POST login/password` with those values signs in.
  - After 60 wrong passwords for `demo` from other addresses, the right one from a new address signs in.
  - From one address, the 61st attempt within 300 s is refused.
  - A `POST login/password` with a wrong CSRF token redirects to the form, which is filled again.
- [ ] **Step 2: Run**; expect failures.
- [ ] **Step 3: Implement.** In `AttemptThrottle::count` path, when `Demo::on()` and the username is `demo`: skip both username counters and use 60 as the per-address limit. In the view, render `value="<?= esc($demoPassword, 'attr') ?>"` and prefill `demo` only when the controller passes a non-null `demoPassword` (demo mode).
- [ ] **Step 4: Run** the test and `modules/Access/Tests`; expect pass.
- [ ] **Step 5: Commit** `Demo mode: filled-in sign-in`.

### Task 4: Playback — Direct Play only, no saved progress

**Files:**
- Modify: `modules/Playback/Services/Sessions/PlaybackService.php`, `modules/Playback/Controllers/StreamController.php`
- Test: `modules/Playback/Tests/DemoPlaybackTest.php` (set up files and requests as the existing playback API tests do)

- [ ] **Step 1: Write the failing tests:** (a) an MP4/H.264/AAC file starts with `mode` = `direct`; (b) the same file with capabilities that force remux or audio transcoding → `403`, code `demo_mode`, no `playback_grants` row; (c) `POST stream/{token}/progress` with `position_ms: 60000, release: false` → 204 and no watch progress row; with `release: true` → 204 and the grant released.
- [ ] **Step 2: Run**; expect (b) and (c) to fail.
- [ ] **Step 3: Implement.** After the decision in `create()` (and in `seek()` for non-direct rows), in demo mode throw `PlaybackException` with error code `demo_mode`, status 403; add its message to the Playback language files (`en`, `ro`, text = `App.demo.refused`). In `progress()`, skip `watchProgress->report()` in demo mode and keep the release.
- [ ] **Step 4: Run** `modules/Playback/Tests`; expect pass.
- [ ] **Step 5: Commit** `Demo mode: direct play, progress not saved`.

### Task 5: Viewing starts no work

**Files:**
- Modify: `modules/Jobs/Services/Scheduler.php`, `modules/Discovery/Services/SuggestionRuns.php`, `modules/Metadata/Services/Sync/PersonLookup.php`, the person, suggestion-cover and TMDB-poster download paths (`modules/Browse/Controllers/PersonController.php`, `modules/Discovery/Controllers/DiscoverController.php`, `modules/Admin/Controllers/ReviewController.php`), `modules/Admin/Controllers/ImportController.php`
- Test: `modules/Access/Tests/DemoBackgroundTest.php`

**Interfaces — Produces:** `Config\Jobs::$demoTypes` (`list<string>`): the schedule entries still enqueued in demo mode, default `['prune_playback_sessions', 'make_thumbnails', 'find_markers', 'file_check']` — take the exact strings from each job's `TYPE` constant; only jobs that stay on the machine.

- [ ] **Step 1: Write the failing tests:** in demo mode (a) `enqueueDue()` enqueues only entries whose type is in `$demoTypes`; (b) `GET /`, `GET suggestions` and `GET people/{id}` leave the `jobs` table unchanged; (c) a poster not yet cached answers 404 and makes no TMDB call (`FakeTmdb` records none); a cached one is served; (d) `GET admin/import` changes no row.
- [ ] **Step 2: Run**; expect failures.
- [ ] **Step 3: Implement** the guards: `SuggestionRuns::requestBuild` and `PersonLookup::request`/`requestInBackground` return without queueing; the three download paths serve only what is cached; `expire()` is skipped.
- [ ] **Step 4: Run** the test and `--testsuite Fast`; expect pass.
- [ ] **Step 5: Commit** `Demo mode: viewing starts no work`.

### Task 6: Interface

**Files:**
- Create: `app/Views/components/demo_banner.php`, link constants on `App\Support\Demo`
- Modify: `app/Views/layouts/main.php`, `modules/Identity/Views/account.php` (no session list, no email), `modules/Admin/Views/dashboard.php` (no server, storage, health, job or stream figures), language files, `public/assets/js/remote.js`, `public/assets/js/update-panel.js`, `public/assets/js/party.js` or the views that load them
- Test: `modules/Access/Tests/DemoInterfaceTest.php`

**Interfaces — Produces:** `<body ... data-demo>` in demo mode; `Demo::SOURCE_URL = 'https://github.com/LogicFramework/Personal-Media-Server'`, `Demo::CREDITS_URL = self::SOURCE_URL . '/blob/main/deploy/demo/CREDITS.md'`; lang key `App.demo.banner` (`en` "Public demo: changes are turned off.", `ro` "Demo public: modificările sunt oprite.").

- [ ] **Step 1: Write the failing tests:** the banner with both links is on `login/password`, `/`, `admin`; `account` contains neither `demo@example.test` nor the session table; `admin` contains no disk size and no activity pill; the player page has no watch-party or remote-control control; with demo off, none of this differs.
- [ ] **Step 2: Run**; expect failures.
- [ ] **Step 3: Implement.** Before editing the dashboard and account views, grep what each prints; hide whole blocks with `Demo::on()`, not single values. The three scripts return early when `document.body.dataset.demo !== undefined`. The activity pill is not rendered.
- [ ] **Step 4: Run** the test and `tests/feature/UiStringsTest.php`; expect pass. Then start the app with `pms.demo=true`, open every navigation entry and every admin page in the browser, and note any email, IP, host size or error text still visible; fix it with a test.
- [ ] **Step 5: Commit** `Demo mode: banner and hidden host data`.

### Task 7: Content set

**Files:**
- Create: `deploy/demo/films.json`, `deploy/demo/fetch_films.py`, `deploy/demo/CREDITS.md`, `deploy/demo/test_fetch_films.py`

**Interfaces — Produces:** `films.json`: list of `{"tmdb_id": int, "title": str, "year": int, "url": str, "license": str, "license_url": str, "authors_died": [int] | null}`. `python3 fetch_films.py <films.json> <destination>` writes `<destination>/<Title> (<year>)/<Title> (<year>).mp4` and a `movie.nfo` carrying the TMDB id (format as `modules/Library/Nfo` reads it).

- [ ] **Step 1: Write the failing test** (`unittest`, no network): a manifest entry is rejected when it has no license URL, a host outside `download.blender.org`, `archive.org`, `upload.wikimedia.org`, a non-HTTPS URL, a title with `/`, `\` or `..`, or a public-domain license whose `authors_died` is empty or holds a year after 1955; a valid entry yields the folder name, the `ffmpeg` argument list and the NFO text.
- [ ] **Step 2: Implement** the script: argument arrays only; download to `*.part`; convert to H.264 yuv420p, height at most 720, AAC, `-maxrate 1500k -bufsize 3000k -movflags +faststart -threads 1`; silent films get a silent AAC track; skip what already exists; write nowhere but `<destination>`.
- [ ] **Step 3: Research the titles.** Prefer several with free English subtitles (saved as `<Title> (<year>).en.srt`, checked to load in demo mode), and include one short series if one can be licensed. For each: confirm the TMDB page exists, the source file downloads, and the license (CC page, or death years of director, writer and composer of the added score — an archive's own modern soundtrack is usually not free, so drop the audio in that case). Fill `films.json` and `CREDITS.md`. Up to 50; report the real count.
- [ ] **Step 4: Run** the unit test (`python3 -m unittest` in the image), then the script for three entries in a scratch folder; check with `ffprobe` that codecs and height match.
- [ ] **Step 5: Commit** `Demo: film manifest and fetch script`.

### Task 8: Deployment files

**Files:**
- Create: `deploy/demo/compose.yaml`, `deploy/demo/nginx.conf`, `deploy/demo/firewall.sh`, `deploy/demo/README.md`
- Modify: `docs/DEPLOYMENT.md`, `docs/SECURITY.md`, `docs/ARCHITECTURE.md` (one ADR line), `CHANGELOG.md`, `README.md` (link to the demo), `TASKS.md`

- [ ] **Step 1: `compose.yaml`:** project `pms-demo`; image `ghcr.io/logicframework/personal-media-server:${PMS_VERSION}`; port `127.0.0.1:7895:80`; `${DEMO_MEDIA}:/media/main:ro`; named volumes `data`, `backups`; network `demo` with subnet `172.31.240.0/24`, IPv6 off; `dns: [127.0.0.1]`; `cpus: 1`, `mem_limit: 1g`, `pids_limit: 300`, `security_opt: [no-new-privileges:true]`; json-file logs 10m × 3; environment `PMS_DEMO`, `PMS_DEMO_PASSWORD`, `PMS_BASE_URL`, `PMS_TRUSTED_PROXIES`, `PMS_TMDB_TOKEN` from `.env`.
- [ ] **Step 2: `nginx.conf`** (server snippet for the reverse proxy): `limit_req` 20 r/s burst 60 per address, `limit_conn` on `/stream/` only, 6 per address and 40 per server (under HTTP/2 every request counts as a connection), `limit_rate 512k` after 2 MB, `client_max_body_size 64k`, `X-Forwarded-For $remote_addr` (replaced, not appended), `proxy_buffering off`, and an `allow <owner>; deny all;` block marked for the seeding stage.
- [ ] **Step 3: `firewall.sh`:** idempotent `apply` / `remove`; for source `172.31.240.0/24`: in `DOCKER-USER` accept `ESTABLISHED,RELATED`, drop the rest; in `INPUT` the same. Includes a systemd unit text so it survives reboot and Docker restarts.
- [ ] **Step 4: `README.md`:** the order of the spec's Deployment section as commands: files, `.env`, fetch films, `up -d`, `pms:user:create demo --admin --password-stdin`, `library:create`, `library:add-folder`, `library:scan`, `metadata:fetch`, review matches, mark some titles watched and several half-watched (demo mode saves no progress), remove the token, `PMS_DEMO=1`, firewall, open nginx; plus the DNS-only record and the checks: from inside the container `getent hosts example.com` and a TCP connect to the gateway and to a LAN address all fail; from outside, sign in, play, try a change.
- [ ] **Step 5: Verify** with `docker compose -f deploy/demo/compose.yaml config` and `bash -n deploy/demo/firewall.sh`.
- [ ] **Step 6: Commit** `Demo: deployment files and docs`.

### Task 9: Release and go live

Needs the owner at several points; do not run unattended.

- [ ] **Step 1:** Full suite on a clean export of `HEAD`; expect pass.
- [ ] **Step 2:** Cut release `0.5.0` with `tools/release/prepare.sh` (read it first), push `main` and the tag; confirm the Release workflow is green and the image is published. The owner approved commit, push and a new image on 2026-12-23.
- [ ] **Step 3:** Check Cloudflare's current service terms about video through the proxy; record the result in `deploy/demo/README.md`.
- [ ] **Step 4:** On the server, follow `deploy/demo/README.md`. The owner enters the TMDB token, runs the root commands (firewall) and confirms the DNS change.
- [ ] **Step 5:** Run the spec's server checks and watch CPU and memory with several players; report before the promotion posts go out.

### Task 10: Televisions (runs after Task 3, before Task 4)

**Files:**
- Modify: `app/Support/DemoRules.php`, `app/Filters/DemoGuard.php` or `modules/Identity/Controllers/Api/DeviceController.php`, `tests/unit/DemoRulesTest.php`, `modules/Access/Tests/DemoGuardTest.php`
- Test: `modules/Access/Tests/DemoTvTest.php`

**Interfaces — Consumes:** `DemoTestCase`, `DemoRules::refuses()`. Read `modules/Identity/Config/Routes.php`, `Filters/DeviceRoutes.php` and `Filters/ViewScope.php` first and confirm the route names below.

- [ ] **Step 1: Write the failing tests:**
  - `testPairingFromStartToSignOut`: in demo mode, anonymous `POST api/v1/devices/pair` -> user code; `GET pair?code=...` signed out -> the sign-in page; `POST login/password` as `demo` -> back on the approval; `POST pair` approves; `POST api/v1/devices/pair/token` -> token; with it `GET api/v1/me` 200, `POST api/v1/playback` starts Direct Play, `POST api/v1/auth/logout` succeeds and the token stops working.
  - `testATelevisionRemovesOnlyItself`: two paired devices; A's `DELETE api/v1/devices/{B}` -> 403 `demo_mode`, B still works; `DELETE api/v1/devices/{A}` succeeds. The same DELETE from a browser session -> 403.
  - `testPasswordTokensStayRefused`: `POST api/v1/devices` and `POST api/v1/auth/password` -> 403.
  - `testAPairedTelevisionCannotChangeAnything`: a watched or favorite call with the token -> 403.
- [ ] **Step 2: Run**; expect failures.
- [ ] **Step 3: Implement** the five entries in `DemoRules` (anchored, one path segment for `{id}`), and the own-device check where the token is known. Whether the approval returns to `/pair` after sign-in is existing behavior: if it does not, make it so in demo mode.
- [ ] **Step 4: Run** the new test, `tests/unit/DemoRulesTest.php` and `--testsuite Fast`; expect pass.
- [ ] **Step 5: Commit** `Demo mode: televisions connect by code`.

