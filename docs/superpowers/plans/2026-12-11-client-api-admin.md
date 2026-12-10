# Client API stage 3 (administration) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A phone app with a `full` device token can do everything the library and administration pages of the web do, with the web's rules.

**Architecture:** New API controllers call the services the web pages call. Logic that lives in a web controller today moves into a service first, and the web controller calls it too. Access is decided by what exists already: `ViewScope` (deny by default), the `profile` and `admin` route filters, `LibraryAccess`, and `SignInService::isPasswordRecentlyConfirmed()`.

**Tech Stack:** PHP (8.4 and 8.3), CodeIgniter 4.7, Shield 1.5, SQLite, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-10-client-api-design.md` (§7, with §5 scopes and password confirmation, §9 tests). Stage 1 is merged; stage 2 (catalog endpoints, signed artwork, `docs/openapi.yaml` and its coverage test) is implemented before this plan.

## Global Constraints

- `declare(strict_types=1)`, PSR-12, typed properties and returns; thin controllers, logic in services. The code also runs on PHP 8.3 (no 8.4-only syntax).
- All user-visible text through `lang()`, `en` and `ro`. No new dependency. No migration is needed.
- PHP-FPM only queues jobs: no external process. Nothing writes under a media root.
- Web behavior does not change: the existing web tests stay green without edits to their assertions.
- Rules are the web's: `profile` filter on every route of this plan (the web requires a selected profile), `admin` filter where the web requires the role, `LibraryAccess` for libraries (owners manage their own), password confirmation exactly where the web asks, audit events with the same names and context.
- A `view` token gets `403 forbidden` on every route of this plan: add nothing to `ViewScope`; add every new route to `REFUSED` in `modules/Identity/Tests/ViewScopeTest.php`. Session-cookie requests keep needing CSRF.
- Password confirmation: the app calls `POST /api/v1/auth/confirm`; valid 900 s per device; refusal `403 password_confirmation_required`. These routes take no password of the one acting in their body.
- No password, password hash, token, token hash, TMDB token or encryption key in any response, log or audit context.
- Errors are `application/problem+json` with a stable `code`. Lists answer `{ "data": [...], "meta": { "page", "per_page", "total" } }`; `?page` and `?per_page` (default 50, max 200) unless a task says otherwise. Timestamps are ISO 8601 UTC (`Y-m-d\TH:i:s\Z`), fields `snake_case`. If stage 2 added a pagination or timestamp helper to `ApiController`, use it instead of the one in Task 1.
- Every task adds its routes (parameters, request body, responses) to `docs/openapi.yaml`; stage 2's coverage test fails otherwise (find it with `grep -rl openapi tests modules/*/Tests`).
- Before every commit: `docker compose exec -T php composer cs` and `docker compose exec -T php composer analyse`, both clean (CI failed on these once). In Git Bash prefix with `MSYS_NO_PATHCONV=1`.
- Tests: `docker compose exec -T php vendor/bin/phpunit <path>`. The full suite takes about 20 minutes.
- Commit after each task on the current branch; never push unless the owner asks.

## Review Focus

- A partial or empty body on a call that replaces settings (sharing, casting, conversion): `422`, nothing is unshared or switched off. Tests in Tasks 2 and 4.
- `"delete_entries": "1"` or `1` instead of `true`: catalog entries are kept. Test in Task 5.
- An administrator resetting their own password from the app (it would end the app's own token): `403 own_account`. Test in Task 3.
- An id of 19 or more digits in an address: `404`, not `500`. Tests in Tasks 1 and 4.
- A member's folder picker with `..`, an absolute path or `?root[]=x`: refused or treated as empty, without saying whether anything exists. Test in Task 5.

## Web actions and their routes

All under `/api/v1`. *c* = password confirmation.

| Web action | API | Task |
|---|---|---|
| `Admin\DashboardController::index` | `GET admin/overview` | 1 |
| `Admin\JobController::index` (jobs, scans, activity) | `GET admin/jobs`, `GET admin/scans`, `GET admin/activity` | 1 |
| `JobController::status` | `GET admin/activity?glance=1` or without | 1 |
| `JobController::retry`, `cancel` | `POST admin/jobs/{id}/retry`, `.../cancel` | 1 |
| `StreamController::index`, `stop` | `GET admin/playback-sessions`, `DELETE admin/playback-sessions/{id}` | 1 |
| `HealthController::index`, `run` | `GET admin/health`, `POST admin/health` | 1 |
| `SettingsController::index`, `save`, `saveCast`, `saveTranscoding`, `reset` | `GET admin/settings`; *c*: `PATCH admin/settings`, `PUT admin/settings/cast`, `PUT admin/settings/transcoding`, `POST admin/settings/reset` | 2 |
| `UserController::index`, `show` | `GET admin/users`, `GET admin/users/{id}` | 3 |
| `UserController::create`, `role`, `password`, `disable`, `enable`, `delete` | *c*: `POST admin/users`, `PUT .../{id}/role`, `PUT .../{id}/password`, `POST .../{id}/disable`, `POST .../{id}/enable`, `DELETE .../{id}` | 3 |
| `UserController::removeDevice` | *c*: `DELETE admin/users/{id}/devices/{device}` | 3 |
| `createProfile`, `renameProfile`, `removePin`, `deleteProfile` | *c*: `POST .../{id}/profiles`, `PATCH .../profiles/{profile}`, `DELETE .../profiles/{profile}/pin`, `DELETE .../profiles/{profile}` | 3 |
| `LibraryController::index` | `GET libraries/manage` (`GET libraries` is stage 2's viewing list) | 4 |
| `LibraryController::show` | `GET libraries/{id}` | 4 |
| `create`, `update`, `scan`, `kind` | `POST libraries`, `PATCH libraries/{id}`, `POST libraries/{id}/scan`, `PUT libraries/{id}/kind` | 4 |
| `share`, `purgeMissing`, `delete` | *c*: `PUT libraries/{id}/sharing`, `POST libraries/{id}/purge-missing`, `DELETE libraries/{id}` | 4 |
| `new`, `newFolder`, folder picker of `FolderAccessController::index` | `GET libraries/browse` | 5 |
| `addFolder`, `removeFolder` | `POST libraries/{id}/folders`, `DELETE libraries/{id}/folders/{folder}` (*c* with `delete_entries`) | 5 |
| `FolderAccessController::index`, `grant`, `revoke` | `GET admin/folders`; *c*: `POST admin/folders`, `DELETE admin/folders/{id}` | 5 |
| `CorrectionController::index`, `file` | `GET admin/files`, `GET admin/files/{id}` | 6 |
| `movie`, `episodes`, `ignore`, `again` | `POST admin/files/{id}/movie`, `.../episodes`, `.../ignore`, `.../recognize` | 6 |
| `ReviewController::index` (queue; find by name) | `GET admin/review`; `GET admin/titles?q=` | 7 |
| `ReviewController::title` (page; TMDB search) | `GET admin/titles/{id}/match`; `GET admin/titles/{id}/search` | 7 |
| `choose`, `merge`, `withoutRecord`, `automatic`, `edit` | `POST admin/titles/{id}/match`, `.../merge`, `.../no-record`, `.../automatic`, `PATCH admin/titles/{id}` | 7 |
| `Browse\TitleController::refresh` | `POST admin/titles/{id}/refresh` | 7 |
| `Browse\TitleController::rescan` | `POST libraries/titles/{id}/scan` | 7 |

No route, with the reason:

- `SetupController::index`, `saveTmdb`, `removeTmdb` (`/admin/setup`): first-run setup and the TMDB token stay on the web (spec §2). `GET admin/overview` carries `setup_open`.
- `UserController::new`, `LibraryController::new`/`newFolder` as pages: forms; their data comes from the routes above.
- An administrator setting **their own** password on `/admin/users/{id}`: `403 own_account` in the API (spec §2: changing one's own password stays on the web).
- `TitleController::show` and the other Browse controllers: viewing, stage 2.

---

### Task 1: API base, overview, jobs, streams and health

**Files:**
- Create: `modules/Library/Controllers/Api/ManagementController.php`; `modules/Admin/Controllers/Api/{OverviewController,JobController,StreamController,HealthController}.php`; `modules/Admin/Services/{Overview,JobControl}.php`; `modules/Identity/Tests/Support/SignedInApp.php`
- Modify: `modules/Identity/Services/IdentityException.php`; `app/Support/Problem.php`; `modules/Admin/Services/HealthReports.php`; `modules/Admin/Config/{Services,Routes}.php`; `modules/Admin/Controllers/{DashboardController,JobController,HealthController}.php`
- Test: `modules/Admin/Tests/{AdminApiAuthorizationTest,OperationsApiTest}.php`

**Interfaces — Produces:**
- `abstract class ManagementController extends \Modules\Identity\Controllers\Api\ApiController` (used by Tasks 2–7):
  - `actor(): \Modules\Library\Services\Actor`
  - `confirmed(): void` — throws `IdentityException::confirmationRequired()` unless `service('signIn')->isPasswordRecentlyConfirmed()`
  - `id(string $value): int` — 0 when longer than 18 characters; routes use `(:num)` and take it as `string`
  - `pageNumber(): int` (≥ 1), `perPage(int $default = 50): int` (1–200)
  - `collection(array $data, int $page, int $perPage, int $total): ResponseInterface`
  - `iso(?int $timestamp): ?string`
- `IdentityException::confirmationRequired(): self` — `password_confirmation_required`, 403, `Identity.error.confirmationRequired`
- `Problem::response(int $status, string $code, string $detail, array $errors = [], array $extra = [])` — `$extra` members are added to the body
- `Overview::counts(): array{setup_open: bool, accounts: int, streams: int, waiting: int, failed: int, problems: int|null}` (moved from `DashboardController`)
- `JobControl::page(?JobStatus $status, int $page, int $perPage): array{jobs: list<array{job: Job, createdAt: int, updatedAt: int, name: string, details: list<string>}>, total: int, counts: array<string, int>}`; `retry(int $actorId, int $jobId, ?string $address): ?bool` and `cancel(...)` (same signature): null = no such job, true records `job.retried` / `job.cancelled` with `{job, type}`
- `HealthReports::requestBy(int $actorId, ?string $address): bool` — true records `health.requested`; the constructor gains `AuditLog`
- Trait `SignedInApp` (uses `SendsDeviceRequests`): `app(User $account, string $platform = 'android'): string` (issues a device, selects the account's first profile, returns the token; resets the `settings` service), `confirm(string $token): void` (`POST api/v1/auth/confirm`, asserts 204), `assertProblem(TestResponse $r, int $status, string $code): void`

**Routes** (group `api/v1/admin`, namespace `Modules\Admin\Controllers\Api`, filter `['profile', 'admin']`):

| Route | Answer |
|---|---|
| `GET overview` | the `Overview::counts()` array |
| `GET jobs?status=&page=&per_page=` | list of `{id, type, name, details, status, progress, attempts, max_attempts, cancel_requested, error, created_at, updated_at}`; `meta.counts` by status. No `payload`, no `reservation`. Unknown `status` = all |
| `GET scans` | the 20 newest: `{id, library_id, library_name, kind, status, started_at, files_seen, files_added, files_changed, files_moved, files_missing, errors, message}` |
| `GET activity` | `service('activity')->snapshot()` with keys `running_for`, `last_sign`, `waiting_by`; with `?glance=1` only `{state, summary}`. `Cache-Control: no-store` |
| `POST jobs/(:num)/retry`, `POST jobs/(:num)/cancel` | `204`; `404 not_found`; `409 job_not_retriable` (`Admin.jobs.notRetried`) / `job_not_cancellable` (`Admin.jobs.notCancelled`) |
| `GET playback-sessions` | list of `{id, username, profile, file, target, mode, status, started_at, seen_at, in_use}` |
| `DELETE playback-sessions/(:segment)` | `204`; `404 not_found` (`Admin.streams.gone`) |
| `GET health` | `{checked_at, requested, worker_connected, results: [{status, name, detail}]}`; `checked_at` null and `results` empty before the first check |
| `POST health` | `202 {"queued": true}`, or `{"queued": false}` when one is already waiting |

- [ ] **Step 1: Write the failing tests**
  - `AdminApiAuthorizationTest` (extends `AdminTestCase`, uses `SignedInApp`) walks **every** registered route starting `api/v1/admin/`, all verbs, placeholders replaced by `1`, so later tasks are covered without edits:
    - `testAnonymousIsRefused` → `401 unauthenticated`
    - `testViewDevicesAreRefused` (`app($this->admin, 'webos')`) → `403 forbidden`
    - `testMembersAreRefused` (`app($this->ana)`) → `403 forbidden`; afterwards `audit_events` has no `settings.changed`, `jobs` no `health_check`, 3 accounts
    - `testCookieRequestsNeedCsrf`: `watchAs($this->admin)`, every `POST|PUT|PATCH|DELETE` with `X-CSRF-TOKEN: wrong` → `403 csrf_invalid`
  - `testAnAdministratorNeedsASelectedProfile`: token without a selected profile → `GET admin/overview` `403 profile_required`.
  - `OperationsApiTest`: `testOverviewCounts` (`accounts` = 3, `problems` null); `testListsRetriesAndCancelsJobs` (a failed and a delayed job as in `OperationsTest`; `meta.counts.failed` = 1; retry `204` and one `job.retried` audit row; retrying it again `409 job_not_retriable`; id 999 and `99999999999999999999` → `404`); `testStreamsAreListedAndStopped` (no key named `token`; stop `204`, again `404`, one `playback.revoked`); `testHealthIsQueuedNotRun` (`202`, one `health_check` job, second call `queued` false, one `health.requested`).
- [ ] **Step 2:** Run `modules/Admin/Tests/AdminApiAuthorizationTest.php` and `OperationsApiTest.php`; expected FAIL (404, no such routes).
- [ ] **Step 3: Implement.** Move the logic into the three services and make `DashboardController`, `JobController` and `HealthController` call them.
- [ ] **Step 4:** Add the routes to `docs/openapi.yaml` and to `ViewScopeTest::REFUSED`. Run `modules/Admin`, `modules/Identity/Tests/ViewScopeTest.php` and the openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: administration API for jobs, streams and health`

### Task 2: Settings

**Files:**
- Create: `modules/Admin/Controllers/Api/SettingsController.php`
- Modify: `modules/Admin/Services/ServerSettings.php`; `modules/Admin/Controllers/SettingsController.php`; `modules/Admin/Config/Routes.php`
- Test: `modules/Admin/Tests/SettingsApiTest.php`

**Interfaces:**
- Consumes: `ManagementController`, `SignedInApp` (Task 1).
- Produces: `ServerSettings::overview(): array{values: array<string, int>, roots: list<string>, cachePath: string, transcode: array, cast: array}` (the arrays `SettingsController::index` builds today; the web controller keeps adding `fields` and `old_settings`).
- `ServerSettings::API_NAMES`: `maxStreams` → `max_streams`, `streamIdleSeconds` → `stream_idle_seconds`, `completedCacheSeconds` → `completed_cache_minutes`, `grantIdleSeconds` → `grant_idle_hours`, `grantLifetimeSeconds` → `grant_lifetime_hours`, `cacheLimitBytes` → `cache_limit_gib`, `cacheHardLimitBytes` → `cache_hard_limit_gib`. The units are those of the web form; `save`, `saveCast`, `saveTranscoding`, `reset` are unchanged.

**Routes** (Task 1's group):

| Route | Body / answer |
|---|---|
| `GET settings` | `{values, ranges: {<name>: {min, max}}, transcoding: {enabled, max_height, heights, encoder, encoders}, cast: {enabled, device, devices, problem, base_url}, media_roots, cache_path}` |
| `PATCH settings` *c* | any of the seven names, integers; merged over the current values, then saved all or nothing → `200` as `GET`. Unknown name, non-integer or empty body → `422 validation_failed`, `errors` keyed by API name |
| `PUT settings/cast` *c* | `{enabled: bool, device: string}`, both required → `200` as `GET`; refusal `422` |
| `PUT settings/transcoding` *c* | `{enabled: bool, max_height: int, encoder: string}`, all required → `200` as `GET`; refusal `422` |
| `POST settings/reset` *c* | `200` as `GET` |

- [ ] **Step 1: Write the failing tests**
  - `testEveryChangeNeedsAConfirmedPassword`: the four writes → `403 password_confirmation_required`, nothing audited; after `confirm()` → `200`; after `travel(901)` → refused again.
  - `testPatchChangesOnlyWhatIsSent`: `{max_streams: 3}` → `200`, `values.max_streams` = 3, the other six as before, one `settings.changed` with only `maxStreams`.
  - `testOneBadValueSavesNothing`: `{max_streams: 3, grant_lifetime_hours: 0}` → `422`, `errors` has `grant_lifetime_hours`, `max_streams` unchanged; `{max_streams: "3"}`, `{nonsense: 1}`, `{}` → `422`.
  - `testAPartialBodyNeverSwitchesAnythingOff`: with casting and conversion on, `PUT cast {device}` and `PUT transcoding {max_height, encoder}` → `422`, both still on; `enabled: false` → off.
  - `testNoSecretIsReturned`: the `GET` body contains neither the TMDB token set for the test nor the encryption key.
- [ ] **Step 2:** Run the file; expected FAIL.
- [ ] **Step 3: Implement.** Move the assembly into `overview()`; the API controller maps names both ways and passes integers to `save()` as strings.
- [ ] **Step 4:** openapi and `ViewScopeTest`; run `modules/Admin`, `ViewScopeTest`, openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: settings in the administration API`

### Task 3: Accounts, their profiles and devices

**Files:**
- Create: `modules/Admin/Services/AccountAdministration.php`; `modules/Admin/Controllers/Api/UserController.php`
- Modify: `modules/Admin/Controllers/UserController.php`; `modules/Admin/Config/{Services,Routes}.php`; `modules/Identity/Controllers/Api/{ApiController,DeviceController}.php`
- Test: `modules/Admin/Tests/UserApiTest.php`

**Interfaces:**
- Consumes: `ManagementController`, `SignedInApp`; `service('accounts')`, `service('profiles')` (`*AsAdmin`), `service('devices')`.
- Produces `AccountAdministration` (moved from the web controller, which calls it):
  - `setRole(int $actorId, int $userId, string $role, ?string $address): int` — libraries disabled (0 unless demoted)
  - `setPassword(int $actorId, int $userId, string $password, ?string $address): void` — then `grants()->revokeAccount($userId, 'password_reset')`
  - `disable(int $actorId, int $userId, ?string $address): void` — then `revokeAccount($userId, 'account_disabled')`
  - `delete(int $actorId, int $userId, ?string $address): void` — `IdentityException::invalid(['account' => lang('Admin.users.ownsLibraries')])` first
  - `librariesOf(int $userId): list<Library>`
- `ApiController::describeDevice(Device $device, ?int $currentId): array` — `{id, name, platform, scope, created_at, last_used_at, current}`, moved from `DeviceController::index`.

**Routes** (Task 1's group). Account = `{id, username, role, disabled}`. Order in every write, as on the web: account exists (`404`), then `confirmed()`, then the action.

| Route | Body / answer |
|---|---|
| `GET users` | list of accounts |
| `GET users/(:num)` | account plus `is_self`, `profiles` (`toPublicArray()`), `libraries: [{id, name}]`, `devices` (`describeDevice`) |
| `POST users` *c* | `{username, password, role}` → `201` account |
| `PUT users/(:num)/role` *c* | `{role}` → `200 {disabled_libraries}` |
| `PUT users/(:num)/password` *c* | `{password}` → `204`; own account → `403 own_account` |
| `POST users/(:num)/disable`, `.../enable` *c* | `204` |
| `DELETE users/(:num)` *c* | `204`; owns libraries `422`; own `403 own_account` |
| `DELETE users/(:num)/devices/(:num)` *c* | `204`; `404` |
| `POST users/(:num)/profiles` *c* | `{name, avatar}` (locale = the request's, as on the web) → `201` profile |
| `PATCH users/(:num)/profiles/(:num)` *c* | `{name}` → `200` profile |
| `DELETE users/(:num)/profiles/(:num)/pin`, `DELETE users/(:num)/profiles/(:num)` *c* | `204` |

- [ ] **Step 1: Write the failing tests**
  - `testEveryChangeNeedsAConfirmedPassword`: all writes → `403 password_confirmation_required`, no new audit row; a missing account id → `404` before that.
  - `testCreatesAnAccount`: `201`, `role` `member`, `account.created` with `by` = the administrator; the response holds no `password`.
  - `testOwnAccountIsProtected`: role, disable, delete and password on oneself → `403 own_account`; the token still answers `GET admin/overview`.
  - `testAPasswordResetEndsThatAccountsDevicesAndGrants`: `app($this->ana)` then reset → her token `401`, her playback sessions revoked.
  - `testDemotingDisablesUngrantedLibraries`; `testAMemberMadeFromAnAdministratorLosesTheAdministrationAtOnce` (second admin's token → `403 forbidden` after demotion).
  - `testAnAccountThatOwnsLibrariesIsNotDeleted` → `422`, `errors.account`.
  - `testManagesProfilesAndDevices`: create, rename, remove PIN, delete (audit `profile.*`); a profile or device of another account → `404`; removed device's token → `401`, `device.revoked` has `by`.
- [ ] **Step 2:** Run the file; expected FAIL.
- [ ] **Step 3: Implement.** Web `UserController` keeps its form-only rule (password typed twice) and calls the service.
- [ ] **Step 4:** openapi and `ViewScopeTest`; run `modules/Admin`, `modules/Identity`, openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: accounts in the administration API`

### Task 4: Libraries

**Files:**
- Create: `modules/Library/Controllers/Api/LibraryController.php`
- Modify: `modules/Library/Services/{LibraryAccess,LibraryException}.php`; `modules/Library/Controllers/{Api/ManagementController,LibraryController}.php`; `modules/Library/Config/Routes.php`
- Test: `modules/Library/Tests/LibraryApiTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `LibraryException::apiCode(): string` — `unknownLibrary|unknownFolder|unknownGrant` → `not_found`; otherwise the error code in snake case (`notGranted` → `not_granted`, `nameTaken` → `name_taken`)
  - `LibraryException::status(): int` — those three 404; `forbidden`, `notGranted` 403; `nameTaken`, `overlap`, `scanActive`, `disabled`, `folderHasEntries`, `grantExists` 409; all others 422
  - `ManagementController::handle()` also turns `LibraryException` into that problem
  - `LibraryAccess::createAndScan(Actor, string $name, LibraryKind, ?int $interval, string $rootKey, string $path): array{library: Library, scanning: bool}` (from the web `create`; `scanning` false when the scan was refused)
  - `LibraryAccess::groupOf(Actor, Library): string` (`own`, `shared`, `server`), `shareCandidates(Actor, Library): list<array{id: int, username: string}>` (everyone but administrators and the owner; calls `manage`)

**Routes** (group `api/v1/libraries`, namespace `Modules\Library\Controllers\Api`, filter `profile`; do not register `GET api/v1/libraries`, it is stage 2's). Library = `{id, name, kind, enabled, scan_interval_minutes, owner: {id, username}|null, shared_with_everyone, group, can_manage}`.

| Route | Body / answer |
|---|---|
| `GET manage` | all visible libraries, disabled ones included; plus top-level `can_create` |
| `POST /` | `{name, kind, scan_interval_minutes?, root, path}` → `201` library plus `scanning`. Interval absent = 1440 (the form's default), `null` = manual |
| `GET (:num)?q=&page=` | library plus `counts: {present, missing, error}`, `scanning`, `last_run: {status, started_at, message}|null` (`message` only for managers), `files: {data: [{id, path, status, playable}], meta}` (100 per page, `q` ≤ 100 characters); managers also get `folders: [{id, root, path}]`, `shared_with: [id]`, `shareable_accounts` |
| `PATCH (:num)` | any of `name`, `scan_interval_minutes`, `enabled`; absent = unchanged → `200` library |
| `POST (:num)/scan` | `{accept_empty?: [folder id]}` → `202 {queued}` |
| `PUT (:num)/kind` | `{kind}` → `200 {changed}` |
| `PUT (:num)/sharing` *c* | `{everyone: bool, accounts: [id]}`, both required → `204` |
| `POST (:num)/purge-missing` *c* | `200 {removed}` |
| `DELETE (:num)` *c* | `204` |

Order, as in the web `change()`: `manage()` (`404` hidden, `403` shared only), then `confirmed()`, then the action. `path` of a file is `relative_path`, which the web shows to every viewer.

- [ ] **Step 1: Write the failing tests** (extends `SessionTestCase`; ana owns `films`)
  - `testAnonymousAndViewDevicesAreRefused`, over the list of this task's and Task 5's `api/v1/libraries/...` routes kept in the test.
  - `testHiddenLibraryIs404AndASharedOneIsReadOnly`: bogdan: `GET` → `404`, absent from `manage`; after sharing: `GET` `200` with `can_manage` false and no `folders`, `shared_with` or `shareable_accounts`; every write → `403 forbidden`.
  - `testOwnerManagesWithoutBeingAdministrator`: patch (name only keeps the interval), scan queues one job and the second answers `queued` false, kind.
  - `testCreateNeedsAGrant`: without one → `403 not_granted`; with one → `201`, `scanning` true, audit `library.created`.
  - `testSharingPurgeAndDeleteNeedThePassword`: refused, then done after `confirm()`; audits `library.shared`, `library.purged`, `library.deleted`; the media files still exist after delete.
  - `testAPartialSharingBodyUnsharesNothing`: shared with all, `{accounts: []}` and `{}` → `422`, still shared.
  - `testCookieRequestsNeedCsrf`; `testAHugeIdIsNotFound` → `404`; `testBadInput`: duplicate name `409 name_taken`, interval `1` and `"60"` → `422 interval`, kind `x` → `422 kind` (a non-integer interval is refused by the controller).
- [ ] **Step 2:** Run the file; expected FAIL.
- [ ] **Step 3: Implement.** The web controller uses `createAndScan`, `groupOf` and `shareCandidates`; its messages and statuses stay.
- [ ] **Step 4:** openapi and `ViewScopeTest`; run `modules/Library`, `ViewScopeTest`, openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: libraries in the API`

### Task 5: Folder picker, library folders and folder access

**Files:**
- Create: `modules/Library/Controllers/Api/FolderAccessController.php`
- Modify: `modules/Library/Services/LibraryAccess.php`; `modules/Library/Controllers/{Api/LibraryController,LibraryController}.php`; `modules/Library/Config/Routes.php`
- Test: `modules/Library/Tests/FolderApiTest.php`

**Interfaces:**
- Consumes: Tasks 1 and 4.
- Produces:
  - `LibraryAccess::picker(?int $restrictedTo, string $rootKey, string $path): array{starts: list<array{root: string, path: string}>, folder: array|null, hasRoots: bool}` — from the web `LibraryController::picker`: with an empty root and exactly one start it opens that one and answers `folder` null if it cannot; a folder asked for by name throws
  - `LibraryAccess::addFolder(...)` now returns `LibraryFolder`

**Routes.** `api/v1/libraries` group of Task 4; folder access in group `api/v1/admin/folders` (namespace `Modules\Library\Controllers\Api`, filter `['profile', 'admin']`).

| Route | Body / answer |
|---|---|
| `GET libraries/browse?root=&path=&library_id=` | `{has_media_roots, starts, folder: {root, path, parent, children}|null}`. With `library_id`: `manage()`, restricted to `restrictedOwner()`. Without: `canCreate()` else `403 not_granted`; restricted to the account unless administrator (what the administrator's grant picker uses) |
| `POST libraries/(:num)/folders` | `{root, path}` → `201 {id, root, path}` |
| `DELETE libraries/(:num)/folders/(:num)` | `{delete_entries?}` → `204`. Only JSON `true` deletes entries, and then *c* |
| `GET admin/folders` | `{grants: [{id, account_id, username, root, path}], accounts: [{id, username}]}` (accounts that are not administrators) |
| `POST admin/folders` *c* | `{account_id, root, path}` → `204` |
| `DELETE admin/folders/(:num)` *c* | `200 {disabled_libraries}` |

Query values that are not strings count as empty, as `folderQuery()` does.

- [ ] **Step 1: Write the failing tests** (extends `SessionTestCase`)
  - `testAMemberSeesOnlyGrantedFolders`: ana's `starts` is `[{main, ana}]` and it is opened, `parent` null; bogdan's folder, `..`, `ana/../bob`, `/etc` and a folder that does not exist outside the grant all → `403 not_granted` with the same `detail`; `?root[]=x&path[]=y` → `200`.
  - `testAnAdministratorOnAMembersLibraryIsBoundByTheOwner`: `library_id` = ana's → only her grant; adding `bob/films` to it → `403 not_granted`.
  - `testWithoutAGrantThereIsNoPicker` → `403`; `testAnotherAccountsLibraryIs404`.
  - `testAddsAndRemovesFolders`: `201`, `409 overlap`, remove with entries → `409 folder_has_entries`; `"1"` and `1` for `delete_entries` keep the entries (`409`); `true` without confirmation → `403`; after `confirm()` → `204`; media files still exist.
  - `testGivesAndTakesAwayFolders`: needs the password; `409 grant_exists`; unknown account `422 unknown_account`; revoke → `disabled_libraries` 1, audits `folder.granted`, `folder.revoked`.
  - `testViewDevicesCannotBrowse` → `403 forbidden`.
- [ ] **Step 2:** Run the file; expected FAIL.
- [ ] **Step 3: Implement.** The web `picker()` calls `LibraryAccess::picker`; its redirect on a refused folder stays.
- [ ] **Step 4:** openapi and `ViewScopeTest`; run `modules/Library`, `modules/Admin/Tests/AdminApiAuthorizationTest.php`, `ViewScopeTest`, openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: folders and folder access in the API`

### Task 6: Files to look at and corrections

**Files:**
- Create: `modules/Catalog/Services/FileCorrections.php`; `modules/Catalog/Controllers/Api/{CorrectionApiController,FileController}.php`; `modules/Metadata/Tests/Support/CorrectionTestCase.php` (the setup, `freshServices` and helpers moved out of `CorrectionTest`)
- Modify: `modules/Catalog/Controllers/CorrectionController.php`; `modules/Catalog/Services/CorrectionException.php`; `modules/Catalog/Config/{Services,Routes}.php`; `modules/Metadata/Tests/CorrectionTest.php`
- Test: `modules/Metadata/Tests/FileApiTest.php`

**Interfaces:**
- Consumes: `ManagementController`, `SignedInApp`; `service('catalogCorrection')`, `service('fileMatching')`.
- Produces:
  - `service('fileCorrections')`, each recording `catalog.corrected` `{action, file_id}`: `movie(int $actorId, int $fileId, string $name, ?int $year, int $part, ?string $address): int` (action `movie`), `episodes(int $actorId, int $fileId, string $name, ?int $year, int $season, array $episodes, ?string $address): int` (`episodes`), `ignore(int $actorId, int $fileId, ?string $address): void` (`ignore`), `recognizeAgain(...)` (`recognize_again`)
  - `CorrectionException::field(): string` — `record` → `tmdb_id`, `merge` → `into`, `numbers` → `episodes`, otherwise the code
  - `abstract class CorrectionApiController extends ManagementController` — `handle()` also maps `CorrectionException`: `unknownTitle|unknownFile` → `404 not_found`; `taken` → `409 taken` with extra member `title_id`; others → `422 validation_failed`, `errors[field()]`

**Routes** (group `api/v1/admin/files`, filter `['profile', 'admin']`). No password confirmation (as on the web).

| Route | Body / answer |
|---|---|
| `GET /?state=review|ignored` (default `review`) | list of `{id, library_id, library_name, path, status, state}`; `meta.counts: {review, ignored}` |
| `GET (:num)` | the above plus `library_kind`, `folder`, `parsed: {kind, title, year, season, episodes, part}|null`, `played_by: [{id, kind, name, year, season, episode, show: {id, name}|null}]` |
| `POST (:num)/movie` | `{name, year?, part?}` (part default 1) → `200 {title_id}` |
| `POST (:num)/episodes` | `{name, year?, season, episodes: [int]}` → `200 {title_id}` |
| `POST (:num)/ignore`, `.../recognize` | `204` |

A `year`, `part` or `season` that is not an integer is passed as -1, a missing `season` too; a non-integer in `episodes` empties the list, so the service refuses as it does for the form.

- [ ] **Step 1: Write the failing tests** (extends `CorrectionTestCase`)
  - `testListsFilesWaitingAndIgnored`, with `per_page=1` and `meta.total`.
  - `testSaysWhatAFileIs`: `movie` → `title_id`, file state `manual`, one audit with `action` `movie`; `GET` shows it under `played_by`.
  - `testSaysWhichEpisodesAFileHolds`: `season: 1, episodes: [3, 4]`.
  - `testIgnoresAndRecognizesAgain` (a `catalog_link` job queued for the second); the media file is untouched.
  - `testRefusals`: `year: "x"` → `422`, `errors.year`; `episodes: []` → `errors.episodes`; movie on a shows library → `errors.kind`; file 999 → `404`; none of them audited.
  - `testOnlyAdministrators`: member token → `403`; view token → `403`.
- [ ] **Step 2:** Run the file; expected FAIL.
- [ ] **Step 3: Implement.** The web controller calls `fileCorrections`; its parsing of form text (`optional()`, `numbers()`) stays there.
- [ ] **Step 4:** openapi and `ViewScopeTest`; run `modules/Metadata/Tests/CorrectionTest.php`, `FileApiTest.php`, `modules/Catalog`, `ViewScopeTest`, openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: file corrections in the API`

### Task 7: Title matching, edit, refresh and rescan

**Files:**
- Create: `modules/Metadata/Services/Review/TitleReview.php`; `modules/Metadata/Controllers/Api/TitleController.php`; `modules/Browse/Controllers/Api/TitleActionController.php`
- Modify: `modules/Metadata/Controllers/ReviewController.php`; `modules/Metadata/Config/{Services,Routes}.php`; `modules/Browse/Controllers/TitleController.php`; `modules/Browse/Config/Routes.php`
- Test: `modules/Metadata/Tests/TitleApiTest.php`

**Interfaces:**
- Consumes: `CorrectionApiController` (Task 6), `ManagementController::handle` with `LibraryException` (Task 4).
- Produces `service('titleReview')` (moved from `ReviewController` and Browse `TitleController`):
  - `title(Actor $actor, int $titleId): ?Title` — visible movie or show only
  - `filesOf(Title $title): array<int, string>` — file names by file id
  - `find(Actor $actor, string $text): list<Title>` — text trimmed to 200 characters, at most 50, empty text = none
  - `choose(int $actorId, int $titleId, int $tmdbId, ?string $address): void` (also `FetchRequest::push()`; action `record`), `merge(int $actorId, int $titleId, int $intoId, ?string $address): void` (`merge`), `withoutRecord` (`no_record`), `automatic` (`automatic`), `edit(int $actorId, int $titleId, string $name, string $overview, ?string $address): void` (`edit`); each records `catalog.corrected` `{action, title_id}`
  - `canRefresh(): bool` (a TMDB token exists); `refresh(Title $top): bool` (`requestRefresh` and, if true, `FetchRequest::push()`)

**Routes.** The first eight: group `api/v1/admin`, namespace `Modules\Metadata\Controllers\Api`, filter `['profile', 'admin']`. Every `{id}` is a movie or show, else `404`.

| Route | Body / answer |
|---|---|
| `GET review` | list of `{id, kind, name, year, reason, candidates: [{tmdb_id, name, original_name, year, overview}]}` |
| `GET titles?q=` | `{data: [{id, kind, name, year, state, match_locked, tmdb_id, reason}], meta}` |
| `GET titles/(:num)/match` | `{title: {id, kind, name, year, overview, state, match_locked, tmdb_id}, files: [{id, name}], reason, candidates, can_search}` |
| `GET titles/(:num)/search?q=&year=` | list of candidates, at most 20; `q` defaults to the title's name, `year` used only when four digits. No token → `409 tmdb_not_configured` (`Metadata.cli.noToken`); unreachable → `502 metadata_unavailable` (`Metadata.web.unreachable`) |
| `POST titles/(:num)/match` | `{tmdb_id}` → `204`; `409 taken` with `title_id`, which the app may pass to `merge` |
| `POST titles/(:num)/merge` | `{into}` → `200 {title_id: into}` |
| `POST titles/(:num)/no-record`, `.../automatic` | `204` |
| `PATCH titles/(:num)` | `{name?, overview?}`; absent = current value, so it is not locked → `204` |
| `POST api/v1/admin/titles/(:num)/refresh` (Browse, `['profile', 'admin']`) | any title id, acts on its movie or show; `202`; `404` without a token (as on the web); `409 nothing_to_refresh` (`Browse.title.refreshNothing`) |
| `POST api/v1/libraries/titles/(:num)/scan` (Browse, `profile`) | scans the library of the title's movie or show: `LibraryAccess::scan` → `202 {queued}`; hidden title `404`, not a manager `403 forbidden` |

- [ ] **Step 1: Write the failing tests** (extends `CorrectionTestCase`, with `FakeTmdb`)
  - `testReviewQueueAndFindByName`; `testShowsATitleWithItsFilesAndCandidates`; an episode or season id → `404` on `match`.
  - `testSearchesTmdb`; without token `409`; with a failing transport `502`.
  - `testAChosenRecordIsLockedAndFetched`: `204`, `match_locked`, one metadata job, audit `record`; a record held by another title → `409 taken` and its `title_id`, nothing audited; then `merge` → `200`, audit `merge`.
  - `testNoRecordAutomaticAndEdit`: `PATCH {name}` locks the name only.
  - `testRefresh`: `202` and one job; nothing to refresh `409`.
  - `testAManagerWhoIsNotAdministratorRescans`: member owner with a token → `202`; shared-only → `403`; hidden → `404`; the same member on any `admin/titles` route → `403`.
- [ ] **Step 2:** Run the file; expected FAIL.
- [ ] **Step 3: Implement.** Both web controllers call `titleReview`; their redirects, messages and `?taken=` stay.
- [ ] **Step 4:** openapi and `ViewScopeTest`; run `modules/Metadata`, `modules/Browse`, `modules/Admin/Tests/AdminApiAuthorizationTest.php`, `ViewScopeTest`, openapi test; expected PASS.
- [ ] **Step 5:** `composer cs`, `composer analyse`, commit `feat: title matching and rescans in the API`

### Task 8: Documents and the full check

**Files:** Modify `docs/API.md`, `docs/SECURITY.md`, `docs/REQUIREMENTS.md` (§5 sentence on catalog and administration endpoints), `docs/ARCHITECTURE.md` (§8, "not built yet"), `TASKS.md`, `CHANGELOG.md`.

- [ ] **Step 1:** Write from what was built:
  - API.md: replace the "Administration API (…not built yet)" table with the routes above, grouped, with the confirmation mark, bodies, error codes; state that a selected profile is required, and that library routes show relative file paths to viewers as the web does (correct the "paths only to administrators" line).
  - SECURITY.md: administration through the API (`full` only, same roles and confirmation, own password refused); SECURITY § Devices says no API route ends the caller's own token — keep that true.
  - TASKS.md: check T13.3 with a *Done* note listing what was not tried (no real app). CHANGELOG: one entry.
- [ ] **Step 2:** `docker compose exec -T php vendor/bin/phpunit` (about 20 minutes) → all pass; `composer cs`, `composer analyse` clean.
- [ ] **Step 3:** One round trip on the running stack with `curl`: sign in as `android`, select a profile, `GET admin/overview`, a write without confirmation (`403`), confirm, the write succeeds, remove the device.
- [ ] **Step 4:** Commit `docs: administration API`
