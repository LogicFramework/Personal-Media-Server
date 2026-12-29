# Easy Install and First-Run Assistant Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** One pasted command installs the published image, and pages in the browser lead a new owner from the first administrator to a scanned library.

**Architecture:** Two new installer scripts in `site/` (served at `personal-media.com`) download the release's `compose.image.yaml`, write `.env` and start the container; they print a setup link whose fragment carries the setup code. A new `WelcomeController` in the Admin module shows five steps and calls the services the administration pages already use; `SetupChecklist` decides the step to resume at and stores "finished or dismissed" in the settings table.

**Tech Stack:** Bash, PowerShell 5.1+, Docker Compose, CodeIgniter 4 (PHP 8.4), Bootstrap 5, vanilla ES modules, PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-29-easy-install-design.md`

## Global Constraints

- Read `CLAUDE.md` first; its non-negotiable rules bind every task. PHP runs only in the container: `docker compose exec -T php vendor/bin/phpunit --filter <Name>`, `docker compose exec -T php composer cs`, `docker compose exec -T php vendor/bin/phpstan analyse --no-progress --memory-limit=1G`.
- `composer cs` must pass on the **whole project** before every commit.
- PSR-12, `declare(strict_types=1)`, typed properties and returns, thin controllers.
- All UI text through `lang()`, in `Language/en` **and** `Language/ro`. `tests/feature/UiStringsTest.php` must stay green.
- No new dependency, no CDN, no build step. No inline `<script>`: scripts are ES modules under `public/assets/js/`.
- PHP-FPM never runs an external process.
- Other sessions share this checkout: commit only the files of the task, by path; never `git commit -a`.
- Module direction (`docs/ARCHITECTURE.md` §3): Admin may use Library, Metadata and Identity; Browse and Identity must not reference Admin.
- Environment names are exactly: `PMS_DIR`, `PMS_MEDIA_PATH`, `PMS_LAN` (`yes`|`no`), `PMS_TLS_DOMAIN`, `PMS_TLS_INTERNAL`, `PMS_BIND`, `PMS_HTTP_PORT`, `PMS_HTTPS_PORT`, `PMS_BASE_URL`, `PMS_VERSION`, `PMS_DRY_RUN`.
- The setup link is `<address>/setup#code=xxxx-xxxx-xxxx-xxxx`: the code only ever in the fragment.
- The installer writes only inside its folder, adds no cron line and no service, and never touches `compose.override.yaml`.
- Compose project name stays `pms-server`.

## Review Focus

1. The pasted command has no terminal on stdin (it is a pipe): questions must be read from `/dev/tty`, and with no terminal at all the script must fail with a clear message instead of hanging or taking an empty answer. Task 6.
2. A media path with spaces (Windows: `D:\My Films`) must reach `.env` and Compose intact. Tasks 6 and 7.
3. Running the one-liner on a computer that already runs a `pms-server` project from another folder must change nothing. Tasks 6 and 7.
4. An administrator who closes the browser in the middle of the assistant must come back to the first step not done, and one who pressed *Do this later* must never be redirected again. Task 3.
5. The setup code must not appear in the page source, a query string, an access log, or in the container log once an account exists. Task 2.

---

### Task 1: Network settings in `compose.image.yaml`

**Files:**
- Modify: `compose.image.yaml`
- Create: `tests/feature/ComposeImageTest.php`
- Modify: `phpunit.dist.xml` (add the test file to the `Fast` suite)

**Interfaces:**
- Produces: `compose.image.yaml` accepts `PMS_BIND` (default `127.0.0.1`), `PMS_HTTPS_PORT` (default `8443`), `PMS_BASE_URL`, `PMS_TLS_DOMAIN`, `PMS_TLS_INTERNAL`, and an optional `env_file` (`${PMS_ENV_FILE:-.env}`, `required: false`), exactly as `compose.prod.yaml` does.

- [ ] **Step 1: Write the failing test** `ComposeImageTest::testItHasTheNetworkSettingsOfTheSourceFile`: read both files as text; for each of `PMS_BIND`, `PMS_HTTPS_PORT`, `PMS_BASE_URL`, `PMS_TLS_DOMAIN`, `PMS_TLS_INTERNAL`, `PMS_TRUSTED_PROXIES`, `PMS_ENV_FILE` assert every line of `compose.prod.yaml` that contains `${NAME` (comments stripped, whitespace trimmed) also occurs in `compose.image.yaml`. Second test `testItStillBuildsNothingAndKeepsTheProjectName`: no `build:` key, `name: pms-server`, image `ghcr.io/logicframework/personal-media-server:${PMS_VERSION:-latest}`.
- [ ] **Step 2: Run** `docker compose exec -T php vendor/bin/phpunit --filter ComposeImageTest` — expected: first test fails.
- [ ] **Step 3: Edit `compose.image.yaml`**: ports become `"${PMS_BIND:-127.0.0.1}:${PMS_HTTP_PORT:-7890}:80"` and `"${PMS_BIND:-127.0.0.1}:${PMS_HTTPS_PORT:-8443}:443"`; add the `env_file` block and the environment lines copied from `compose.prod.yaml`. Rewrite the header comment: the one-line installer first, the manual way second, user changes in `compose.override.yaml`.
- [ ] **Step 4: Run the test** — expected: PASS. Also `docker compose -f compose.image.yaml config -q` with `PMS_MEDIA_PATH=/tmp` on the host — expected: no output.
- [ ] **Step 5: Commit** `compose.image.yaml tests/feature/ComposeImageTest.php phpunit.dist.xml` — "Give the image Compose file the network settings".

---

### Task 2: The setup link

**Files:**
- Modify: `modules/Identity/Commands/SetupCode.php`, `modules/Identity/Views/setup/account.php`, `modules/Identity/Language/{en,ro}/Identity.php`, `docker/aio/bootstrap.sh`
- Create: `public/assets/js/setup-code.js`, `tests/js/setup-code.test.mjs`
- Test: `modules/Identity/Tests/FirstSetupTest.php`

**Interfaces:**
- Produces: `pms-spark pms:setup:code --link [--base <url>]` prints exactly one line, `<base>/setup#code=<code>` (base without trailing slash; without `--base`, the path only: `/setup#code=<code>`), or nothing and exit status 0 when an account exists. Without `--link` the command behaves as today.
- Produces: `setup-code.js` exports `codeFromFragment(hash: string): string|null` — returns the code for `#code=ab12-cd34-ef56-ab78` (16 hex digits, hyphens optional, case-insensitive, returned as typed), `null` for anything else.

- [ ] **Step 1: Write the failing tests.** In `FirstSetupTest`: `testTheLinkOptionPrintsOnlyTheLinkWithTheCodeInTheFragment` (output matches `~^https://nas\.local/setup#code=[0-9a-f]{4}(-[0-9a-f]{4}){3}\n$~` for `--base https://nas.local/`), `testTheLinkOptionPrintsNothingOnceAnAccountExists`, `testTheSetupPageLoadsTheCodeScriptAndNeverContainsTheCode` (page contains `setup-code.js`; does not contain the code from `service('firstSetup')->code()`). In `tests/js/setup-code.test.mjs`: valid with and without hyphens, upper case, `#code=` empty → null, `#other=…` → null, 15 digits → null, a value with `<` → null.
- [ ] **Step 2: Run** the PHP filter and `node --test tests/js/setup-code.test.mjs` — expected: FAIL.
- [ ] **Step 3: Implement.** `SetupCode`: the `--link` and `--base` options. `setup-code.js`: `codeFromFragment`, and on load, when it returns a code, set `#code`'s value, call `history.replaceState(null, '', location.pathname)` and move focus to `#username`. The view loads it as `<script type="module">` with the project's asset helper (see how `layouts/main` loads modules) and shows the command block only inside a `<details>` titled `Identity.setup.noCode` ("No code? Get it on the server"); the intro text says the installer's link fills the code in. Update both language files (`intro`, new `noCode`; `created` now says the next pages finish the setup).
- [ ] **Step 4: `docker/aio/bootstrap.sh`**: replace the last two lines' message. After "PMS is ready.", run `link=$(runuser -u www-data -- php spark pms:setup:code --link ${base:+--base "$base"} 2>/dev/null || true)` where `base` is `PMS_BASE_URL`, else `https://$PMS_TLS_DOMAIN` (with `:$PMS_HTTPS_PORT` when internal and not 443), else empty; when `link` is not empty print `First start: open <link>` (for a bare path: `First start: open this server's address followed by <link>`). Nothing is printed when an account exists.
- [ ] **Step 5: Run** both test commands and `bash -n docker/aio/bootstrap.sh` — expected: PASS, no output.
- [ ] **Step 6: Commit** the files above — "Carry the setup code in the link".

---

### Task 3: Where the assistant resumes

**Files:**
- Modify: `modules/Admin/Services/SetupChecklist.php`, `modules/Admin/Config/Services.php` (constructor argument, if one is added)
- Test: `modules/Admin/Tests/SetupChecklistTest.php`

**Interfaces:**
- Produces, on `SetupChecklist`:
  - `public const STEPS = ['library', 'tmdb', 'devices', 'ready'];`
  - `resumeStep(): string` — `'library'` while no library exists; else `'tmdb'` while no token is set and the step was not passed; else `'devices'` while not passed; else `'ready'`.
  - `pass(string $step): void` — records that `tmdb` or `devices` was seen or skipped (any other name: `InvalidArgumentException`).
  - `close(): void` — finished or dismissed, for good.
  - `isOpen(): bool` — true until `close()` was called.
- State lives in the settings table (`service('settings')`), keys `Modules\Admin\Services\SetupChecklist.passed` (comma-separated step names) and `.closed` (`'1'`), the way `TmdbTokenStore` uses it. `state()` and `isComplete()` are unchanged.

- [ ] **Step 1: Write the failing tests:** `testItResumesAtTheFirstStepNotDone` (a data provider over: no library → `library`; library, no token → `tmdb`; library, token → `devices`; library, tmdb passed → `devices`; both passed → `ready`), `testItStaysOpenUntilClosedAndThenNeverOpensAgain` (also after `Services::setupChecklist(false)` — a new instance reads the stored value), `testPassingAnUnknownStepIsRefused`.
- [ ] **Step 2: Run** `--filter SetupChecklistTest` — expected: FAIL.
- [ ] **Step 3: Implement** the four methods.
- [ ] **Step 4: Run** the filter, `composer cs`, PHPStan — expected: PASS, clean.
- [ ] **Step 5: Commit** — "Let the setup checklist say where the assistant resumes".

---

### Task 4: The assistant's pages (library, TMDB, ready)

**Files:**
- Create: `modules/Admin/Controllers/WelcomeController.php`, `modules/Admin/Views/welcome/{layout,library,tmdb,ready}.php`, `modules/Admin/Filters/WelcomeRedirect.php`, `public/assets/js/welcome-ready.js`, `modules/Admin/Tests/WelcomeTest.php`
- Modify: `modules/Admin/Config/Routes.php`, `modules/Admin/Language/{en,ro}/Admin.php`, `modules/Admin/Views/setup.php` (link "Run the assistant again"), `modules/Admin/Controllers/SetupController.php` (`again()`), `modules/Identity/Controllers/SetupController.php` (redirect), the filter registration (see Step 4), `modules/Admin/Tests/AdminAuthorizationTest.php`

**Interfaces:**
- Consumes: Task 3's `resumeStep()`, `pass()`, `close()`, `isOpen()`; `service('folderAccess')->picker(?int $restrictedTo, string $root, string $path): array` and `service('libraryAccess')->createAndScan(Actor $actor, string $name, LibraryKind $kind, ?int $interval, string $rootKey, string $path): array{library, scanning}` (as `LibraryController::new` and `::create` use them; the scan interval is the default the *New library* form sends); `Services::tmdbSetup()->save(int $actorId, string $token, string $address): ?string`; `Services::healthReports()->latest()` and `->requestBy()`; `service('activity')->glance()` through the existing `GET /admin/jobs/status`.
- Produces — routes in a group `welcome`, namespace `Modules\Admin\Controllers`, filters `['profile', 'admin']`:

| Route | Method | Does |
|---|---|---|
| `GET /welcome` | `index` | 302 to `/welcome/<resumeStep()>` |
| `GET /welcome/library` | `library` | folder picker (query `root`, `path`), name, kind (Movies, Shows, Mixed), the libraries made so far, *Add another* / *Continue* (to `/welcome/tmdb`, shown only when a library exists) |
| `POST /welcome/library` | `createLibrary` | `createAndScan`; back to `/welcome/library` with the message |
| `GET /welcome/tmdb` | `tmdb` | token field, link to `https://www.themoviedb.org/settings/api`, *Skip* |
| `POST /welcome/tmdb` | `saveTmdb` | `tmdbSetup()->save`; on success `pass('tmdb')`, to `/welcome/devices` |
| `POST /welcome/skip/(:segment)` | `skip/$1` | `pass($1)` for `tmdb` or `devices` (else 404); to the next step |
| `GET /welcome/ready` | `ready` | scan progress, health results, three links, *Finish* |
| `POST /welcome/finish` | `finish` | `close()`; to `/` |
| `POST /welcome/later` | `later` | `close()`; to `/admin/setup` |
| `POST /admin/setup/assistant` | `SetupController::again` | reopens nothing; redirects to `/welcome/library` |

- `GET /welcome/devices` is Task 5; until then the route table reserves the name and `skip/tmdb` targets it.
- Every page uses `welcome/layout.php`: "Step N of 5" (the administrator is step 1), *Back* to the previous step, the *Do this later* form. A step may always be opened directly, in any state, also after `close()`.
- `WelcomeRedirect` (a `before` filter): for a signed-in administrator requesting `GET /` while `isOpen()`, redirect to `/welcome`. No effect on any other path, on other roles, or in demo mode (`PMS_DEMO`).

- [ ] **Step 1: Write the failing tests** in `WelcomeTest` (extends `AdminTestCase`):
  - `testOnlyAdministratorsGetIn` — a member gets the refusal the other admin pages give; signed out gets the sign-in redirect; add the nine routes to the lists in `AdminAuthorizationTest`.
  - `testTheStartGoesToTheStepToResume` — with a library and no token: `Location` ends in `/welcome/tmdb`.
  - `testTheLibraryStepCreatesALibraryAndQueuesItsScan` — POST with a root key from `config(Pms::class)->mediaRoots`, `path=''`, `name=Films`, `kind=movies`: a library named Films exists, a scan job is queued (assert the way `modules/Library/Tests` does for `createAndScan`), the page then lists "Films" and shows *Continue*.
  - `testWithoutAMediaFolderTheLibraryStepSaysWhatToSet` — `mediaRoots = ''`: body contains `PMS_MEDIA_PATH`, no form.
  - `testABadTokenStaysOnTheStepAndIsNotPutBackInThePage`, `testSkippingTmdbGoesToDevicesAndIsRemembered`.
  - `testFinishAndLaterBothCloseTheAssistant`.
  - `testAnAdministratorLandsOnTheAssistantUntilItIsClosed` — `GET /` redirects to `/welcome` while open; after `later`, `GET /` is the home page; a member is never redirected.
  - `testTheReadyStepShowsFailedChecksWithTheirAdvice` — record a report with one failed `CheckResult`; its title and advice are in the body.
  - `testCreatingTheFirstAdministratorLeadsToTheAssistant` — in `FirstSetupTest`: the redirect after `POST /setup` is `/welcome`.
- [ ] **Step 2: Run** `--filter 'WelcomeTest|FirstSetupTest|AdminAuthorizationTest'` — expected: FAIL.
- [ ] **Step 3: Implement** controller, views and language keys (`Admin.welcome.*`). The library view reuses the picker partial of `Modules\Library\Views\libraries\new` if it is one; otherwise render the picker data the same way with `address` = `/welcome/library`. `ready.php` requests a health check when none was recorded (`requestBy`) and loads `welcome-ready.js`, which polls `GET /admin/jobs/status` (the interval the activity panel uses) and writes its `summary` into the page until `state` is idle.
- [ ] **Step 4: Register `WelcomeRedirect`** for the route `/` only. Find how another module adds a filter to a route it does not own (search `Config/Registrar.php` files for `Filters`); Browse must not name Admin. `Identity\SetupController::create` redirects to `/welcome` (a plain path, no reference to Admin classes).
- [ ] **Step 5: Run** the filter of Step 2, `--testsuite Fast`, `composer cs`, PHPStan — expected: PASS, clean.
- [ ] **Step 6: Commit** — "Add the first-run assistant".

---

### Task 5: Other devices and the certificate

**Files:**
- Create: `modules/Admin/Services/Reachability.php`, `modules/Admin/Views/welcome/devices.php`, `modules/Admin/Tests/ReachabilityTest.php`
- Modify: `modules/Admin/Controllers/WelcomeController.php`, `modules/Admin/Config/{Routes,Services}.php`, `modules/Admin/Language/{en,ro}/Admin.php`, `modules/Admin/Tests/WelcomeTest.php`; `docker/aio/` only if Step 1 says so

**Interfaces:**
- Produces: `Reachability::__construct(string $baseUrl, bool $internalTls, string $rootCertificateFile)`; `mode(): string` — `'local'` (base URL host is `localhost` or `127.*`), `'own-authority'` (`$internalTls`), else `'public'`; `rootCertificate(): ?string` — the PEM text when mode is `own-authority` and the file is readable, else null. `Services::reachability()` builds it from `config('App')->baseURL`, the `PMS_TLS_INTERNAL` environment value and the certificate path.
- Produces: `GET /welcome/devices` (`devices`) and `GET /welcome/certificate` (`certificate`): 200 with `Content-Type: application/x-x509-ca-cert`, `Content-Disposition: attachment; filename="pms-root-ca.crt"`; 404 when `rootCertificate()` is null.

- [ ] **Step 1: Find out whether PHP-FPM can read the certificate** (the spec's **(validate)**). Caddy writes `/data/caddy/data/caddy/pki/authorities/local/root.crt`; `entrypoint.sh` chowns `/data/caddy` to `www-data` at start. Check which user Caddy runs as in `docker/aio/supervisord.conf` and the mode of files it creates. If FPM's user can read it, use that path. If not, have `docker/aio/caddy.sh`'s start (or a line in `run.sh`) copy **only `root.crt`** to `/data/status/pms-root-ca.crt` with mode 644 once it exists, and use that path. Write the finding into `docs/DEPLOYMENT.md` in Task 8 and remove the marker in the spec.
- [ ] **Step 2: Write the failing tests.** `ReachabilityTest`: the three modes from base URLs `http://localhost:7890/`, `https://192.168.1.10:8443/` with internal TLS, `https://pms.example.com/`; `rootCertificate()` null in `local` and `public` even when the file exists, null when the file is missing, the text when present. `WelcomeTest`: `testTheCertificateIsServedOnlyWithTheOwnAuthorityAndOnlyToAdministrators` (404 otherwise; member refused), `testTheDevicesStepSaysWhatIsTrueNow` (one assertion per mode: `local` shows the command containing `PMS_LAN=yes`; `own-authority` shows the download button and the per-device sections; `public` shows neither), `testOpeningTheDevicesStepDoesNotPassItButContinueDoes`.
- [ ] **Step 3: Run** `--filter 'ReachabilityTest|WelcomeTest'` — expected: FAIL.
- [ ] **Step 4: Implement.** The devices view: per-device instructions as `<details>` (Windows, macOS, iPhone and iPad, Android, Firefox, Linux) with the text of `docs/DEPLOYMENT.md` "HTTPS on the home network", and its limits (most TVs, Cast) as a visible note. The `local` command is the one-liner with `PMS_LAN=yes` in front, for both shells. *Continue* posts to `/welcome/skip/devices`.
- [ ] **Step 5: Run** the filter, `composer cs`, PHPStan — expected: PASS, clean.
- [ ] **Step 6: Commit** — "Explain other devices in the assistant and serve the root certificate".

---

### Task 6: The installer for Linux and macOS

**Files:**
- Create: `site/install.sh`, `tests/feature/SiteInstallScriptTest.php`
- Modify: `phpunit.dist.xml` (Fast suite)

**Interfaces:**
- Consumes: Task 1's Compose file (downloaded from `https://raw.githubusercontent.com/LogicFramework/Personal-Media-Server/v<version>/compose.image.yaml`); Task 2's `pms:setup:code --link --base <address>`.
- Produces: `site/install.sh`, run as `curl -fsSL https://personal-media.com/install.sh | bash`. The whole script is wrapped in a `main` function called on the last line, so that a cut-off download runs nothing.
- Constant `MIN_VERSION` = the release that first contains this work (set in Task 8, Step 4; until then `0.0.0`).

Behavior, in order (each numbered point of the spec's "What it does" and "Compose file"; the source `install.sh` in the repository root is the model for `setting`, `save`, `busy`, `free_port`, `lan_address`, the summary box and the failure log):

1. Needs `docker`, `docker compose`, a running daemon, `curl`. Each missing one: one line and exit 1.
2. `dir=${PMS_DIR:-$HOME/pms}`. If `docker compose ls --all --format json` lists a project `pms-server` whose config file is not in `dir`: print that folder, say how to update it there, exit 1, write nothing.
3. Answers: `PMS_MEDIA_PATH` and `PMS_LAN` from the environment win; else `.env`; else asked from `/dev/tty`. No terminal and no media folder: exit 1 with the line to run instead. Default for the network question: yes when `SSH_CONNECTION` is set, else no. An explicit `PMS_LAN` rewrites `PMS_BIND`, `PMS_TLS_INTERNAL`, `PMS_TLS_DOMAIN` (and `PMS_HTTPS_PORT` when unset); `PMS_LAN=no` sets `PMS_BIND=127.0.0.1` and removes the two TLS keys. `.env` is rewritten as a whole (one line per key, mode 600), not appended to.
4. Version: `PMS_VERSION` from the environment, else the first `tag_name` of `https://api.github.com/repos/LogicFramework/Personal-Media-Server/releases?per_page=1` (pre-releases included). Lower than `MIN_VERSION`: exit 1 with a message. Saved as `PMS_VERSION` in `.env`.
5. Download the Compose file to `compose.yaml.new`, check it is not empty and contains `name: pms-server`, then move it over `compose.yaml`.
6. `docker compose pull`, `docker compose up -d --wait`; on failure the last 40 log lines and exit 1.
7. The summary box. On a server with no account, "Open:" is the output of `pms:setup:code --link --base <address>`. With the own certificate: one line that the browser warns once and the assistant fixes it. With `PMS_BIND=127.0.0.1` and `SSH_CONNECTION` set: the `ssh -L <port>:localhost:<port> <this host>` line. "Next update:" is the one-liner. One line: "Your own changes go in $dir/compose.override.yaml".
8. `PMS_DRY_RUN=1`: after step 4, print the `.env` content, the Compose address and each docker command prefixed with `would run: `; write and start nothing.

- [ ] **Step 1: Write the failing tests** in `SiteInstallScriptTest` (the structure of `tests/feature/InstallScriptTest.php`: skipped off Linux, a temp folder as `HOME`, stand-ins for `docker` and `curl` on `PATH` that log their arguments; the `curl` stand-in serves a fixed releases JSON and a copy of `compose.image.yaml`):
  - `testAFreshInstallWritesEnvAndComposeAndEndsWithTheSetupLink` — `PMS_MEDIA_PATH=<tmp>/media PMS_LAN=no`: `.env` has `PMS_MEDIA_PATH`, `PMS_BIND="127.0.0.1"`, `PMS_HTTP_PORT`, `PMS_VERSION="9.9.9"`, mode 600; `compose.yaml` exists; output contains `/setup#code=`; the docker log has `pull` before `up -d --wait`.
  - `testNetworkAccessWritesTheCertificateSettings` — `PMS_LAN=yes PMS_TLS_DOMAIN=192.168.1.10`.
  - `testAnUpdateAsksNothingAndKeepsEnvButMovesTheVersion`.
  - `testAnAnswerInTheEnvironmentBeatsEnv` — saved `127.0.0.1`, run with `PMS_LAN=yes`; and back with `PMS_LAN=no` (TLS keys gone).
  - `testAMediaFolderWithSpacesSurvives` — folder `my films`.
  - `testWithoutATerminalAndWithoutAMediaFolderItStopsAndWritesNothing` — stdin from `/dev/null`, run under `setsid` so there is no controlling terminal.
  - `testAnotherInstallationOnThisComputerIsNotTouched` — the `docker` stand-in reports `pms-server` at another path: exit 1, no `.env`, no `up` in the log.
  - `testAReleaseOlderThanTheMinimumIsRefused`, `testAnEmptyComposeDownloadReplacesNothing`, `testAFailedStartPrintsTheLogAndFails`.
  - `testADryRunWritesAndStartsNothing`.
  - `testTheScriptIsOneFunctionCalledOnItsLastLine` — the last non-empty line is `main "$@"`; `bash -n` exits 0.
- [ ] **Step 2: Run** `--filter SiteInstallScriptTest` — expected: FAIL (no script).
- [ ] **Step 3: Write `site/install.sh`.**
- [ ] **Step 4: Run** the filter; `shellcheck site/install.sh` if ShellCheck is available (`docker run --rm -v "$PWD:/mnt" koalaman/shellcheck:stable site/install.sh` needs a download: skip it and say so in the report rather than pulling an image unasked) — expected: PASS.
- [ ] **Step 5: Commit** — "Add the one-line installer for Linux and macOS".

---

### Task 7: The installer for Windows

**Files:**
- Create: `site/install.ps1`, `tests/feature/SiteInstallPowerShellTest.php`

**Interfaces:**
- Produces: `site/install.ps1`, run as `irm https://personal-media.com/install.ps1 | iex`; the same eight behaviors as Task 6 with these differences: the folder is `$env:PMS_DIR` or `$HOME\pms`; questions use `Read-Host` (when `[Environment]::UserInteractive` is false and the answer is missing: stop with the message); no SSH rules; the media path is written to `.env` with forward slashes; files are written as UTF-8 without a byte-order mark; it must run on Windows PowerShell 5.1 (no `&&`, `??`, ternary). The root `install.ps1` is the model for the helpers. The script body is one function invoked on the last line.

- [ ] **Step 1: Write the tests.** `SiteInstallPowerShellTest` is skipped unless `pwsh` is on `PATH` (it is not in the PHP container; say so in the report). It runs the script with `PMS_DRY_RUN=1`, `PMS_MEDIA_PATH` set to a temp folder containing a space, `PMS_LAN=no`, `PMS_VERSION=9.9.9` and asserts: exit 0; output has `PMS_MEDIA_PATH=` with forward slashes and the space intact, `PMS_BIND="127.0.0.1"`, `would run: docker compose pull`, `would run: docker compose up -d --wait`; no `pms` folder was created. Second test, always run: the file contains none of ` && `, ` ?? `, `?.` outside strings (a regular expression over non-comment lines), and its last non-empty line invokes the function.
- [ ] **Step 2: Run** `--filter SiteInstallPowerShellTest` — expected: the static test fails (no file).
- [ ] **Step 3: Write `site/install.ps1`.**
- [ ] **Step 4: Run** the filter. On this Windows computer also run the dry run for real: `$env:PMS_DRY_RUN='1'; $env:PMS_MEDIA_PATH='D:\'; $env:PMS_LAN='no'; $env:PMS_VERSION='9.9.9'; powershell -NoProfile -ExecutionPolicy Bypass -File site\install.ps1` — expected: the `.env` lines and the two `would run:` lines, nothing written under `$HOME\pms`.
- [ ] **Step 5: Commit** — "Add the one-line installer for Windows".

---

### Task 8: Documents, site and the minimum version

**Files:**
- Modify: `README.md`, `site/index.html`, `site/llms.txt`, `docs/DEPLOYMENT.md`, `docs/SECURITY.md`, `docs/UI-UX.md`, `docs/API.md` (only if it lists web routes), `CHANGELOG.md`, `TASKS.md`, `site/install.sh`, `site/install.ps1`, `docs/superpowers/specs/2026-12-29-easy-install-design.md`

- [ ] **Step 1: README.** "Quick start" becomes: the two one-liners, one sentence on the two questions, "then follow the pages". The hand-written Compose file moves below as "Manual installation" and says the container log shows the first link. "Install from source" says who it is for. Update "To update".
- [ ] **Step 2: Site.** The install section of `site/index.html` shows the two commands (drop "Git" from what is needed) and the update line; bump the cache-busting query on changed assets the way earlier commits to `site/` did; `llms.txt` the same facts.
- [ ] **Step 3: Docs.** `DEPLOYMENT.md`: the published image section describes the installer, its folder, `compose.override.yaml`, `PMS_LAN`, the refusal next to another installation, the dry run; "HTTPS on the home network" points to the assistant's download and keeps the `docker compose cp` line as the fallback; record Task 5 Step 1's finding. `SECURITY.md`: the code is printed to the container log only while no account exists, the fragment link, the certificate route (public part only, administrators only). `UI-UX.md`: the assistant's steps and rules. `CHANGELOG.md` and a ticked `TASKS.md` entry.
- [ ] **Step 4: Minimum version.** Read the latest tag (`git describe --tags --abbrev=0`), set `MIN_VERSION` in both installers to the next patch version, and state in the report that the installer refuses older releases, so **the site must not be published before that release exists** (the Pages workflow publishes on push to `main`; pushing and releasing are the owner's decision — do neither).
- [ ] **Step 5: Run** `--testsuite Fast`, `--filter 'Welcome|SetupChecklist|FirstSetup|Reachability|SiteInstall|ComposeImage|AdminAuthorization|UiStrings'`, `node --test tests/js/`, `composer cs`, PHPStan — expected: all pass.
- [ ] **Step 6: Commit** — "Document the one-line installer and the assistant".
