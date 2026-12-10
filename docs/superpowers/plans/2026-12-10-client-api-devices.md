# Client API stage 1 (devices) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A native or TV app can connect to the server with its own revocable token, by password or by a code approved in the browser, and use the existing `/api/v1` endpoints.

**Architecture:** Shield issues the access token; a `devices` row keeps what a browser keeps in its session (selected profile, PIN mark, password confirmation). A `ClientContext` hands `SignInService` and `ActiveProfile` either the session or the device row, so controllers and services do not change. A global filter authenticates `Bearer` requests and applies the `view` scope as an allow-list.

**Tech Stack:** PHP 8.4, CodeIgniter 4.7, Shield 1.5 (`AccessTokens` authenticator), SQLite, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-10-client-api-design.md` (§5, and `/server` and CORS).

## Global Constraints

- `declare(strict_types=1)`, PSR-12, typed properties and returns; thin controllers, logic in services.
- All user-visible text through `lang()`, with `en` and `ro`.
- No new dependency. Schema changes only through migrations.
- No token, device code, user code or password in logs or audit context. Codes and tokens are stored hashed.
- Cookie-session behavior of the web and of `/api/v1` does not change.
- Platforms: `android`, `ios`, `google_tv`, `webos`, `tizen`. Scopes: `view`, `full`. The last three platforms always get `view`; pairing always gives `view`.
- A device token ends after 90 days without use, with no absolute limit.
- Pairing: `expires_in` 600, `interval` 5, user code 8 characters from `BCDFGHJKLMNPQRSTVWXZ23456789`, shown `XXXX-XXXX`.
- Errors are `application/problem+json` with stable `code`.
- Run tests with `docker compose exec php vendor/bin/phpunit <path>`.
- Commit after each task on a branch `feat/client-api-devices`; never push unless the owner asks.

## Review Focus

- `Authorization: Basic …` added by a reverse proxy in front of the server: the cookie session keeps working (only `Bearer` selects token authentication). Test in Task 2.
- A user code typed in lower case, with spaces or without the hyphen: accepted. Test in Task 4.
- Scanning the TV's address while signed out: after sign-in the user lands on `/pair` again. Test in Task 5.
- A TV polling after the code was already redeemed, or two polls at once: exactly one token is issued. Test in Task 4.
- An app signing in again with an old, revoked token still in its header: `POST /api/v1/devices` ignores the header and succeeds. Test in Task 2.

---

### Task 1: Device tokens

**Files:**
- Create: `modules/Identity/Database/Migrations/2026-12-17-000001_CreateDevices.php`, `modules/Identity/Services/Device.php`, `modules/Identity/Services/IssuedDevice.php`, `modules/Identity/Services/DeviceService.php`, `app/Config/AuthToken.php`
- Modify: `app/Config/Auth.php` (add `'tokens' => AccessTokens::class` to `$authenticators`; the chain stays `['session']`), `modules/Identity/Config/Services.php`
- Test: `modules/Identity/Tests/DeviceServiceTest.php`

**Interfaces — Produces:**
- Table `devices`: `id`, `user_id` (FK, cascade), `identity_id` (Shield token row), `name` (1–60), `platform`, `scope`, `state` TEXT JSON default `{}`, `created_at` (unix integer).
- `Device { int $id; int $userId; int $identityId; string $name; string $platform; string $scope; array $state; int $createdAt; ?string $lastUsedAt }`, `Device::isView(): bool`
- `IssuedDevice { Device $device; string $token }`
- `service('devices')`:
  - `create(User $account, string $name, string $platform, bool $paired, ?string $address): IssuedDevice`
  - `authenticate(string $token): ?array{0: User, 1: Device}`
  - `forAccount(int $userId): list<Device>` (usable ones only)
  - `revoke(int $userId, int $deviceId, ?string $address = null): bool`
  - `saveState(int $deviceId, array $state): void`
- Event `DeviceService::REVOKED = 'device.revoked'` with `(int $userId, int $deviceId)`.
- `Config\AuthToken extends \CodeIgniter\Shield\Config\AuthToken` with `$unusedTokenLifetime = 90 * DAY`.

- [ ] **Step 1: Write the failing tests**
  - `testPasswordSignInOnAPhoneIsFull` / `testATelevisionIsAlwaysViewOnly` (each of `google_tv`, `webos`, `tizen`) / `testPairingIsViewOnlyOnAPhoneToo`.
  - `testUnknownPlatformAndBlankNameAreRefused` → `IdentityException` `validation_failed`.
  - `testTheTokenIsNotStored`: the raw token appears in no column of `devices` or `auth_identities`.
  - `testRevokedExpiredAndForeignTokensDoNotAuthenticate`: after `revoke`; after travelling 91 days from last use; a made-up string. `revoke` with another account's id returns false and the token still works.
  - `testSigningOutEveryoneEndsDeviceTokens`: `accounts->setPassword`, `accounts->disable` each → `authenticate` null and `forAccount` empty.
- [ ] **Step 2:** Run the file; expected FAIL (class not found).
- [ ] **Step 3: Implement.** Token via `$account->generateAccessToken($name)`; lookup via `auth('tokens')->getAuthenticator()->check(['token' => $token])`, then refuse when banned, when there is no `devices` row, or when `createdAt <=` the account's `sessionsRevokedAt` (reuse `SignInService`'s private rule through a new `public function revokedAt(int $userId): int`). Revoking deletes both rows and records `device.revoked`; creating records `device.added`.
- [ ] **Step 4:** Run the file; expected PASS. Run `modules/Identity`; expected PASS.
- [ ] **Step 5: Commit** `feat: device access tokens`

### Task 2: Token requests

**Files:**
- Create: `modules/Identity/Services/ClientContext.php`, `modules/Identity/Filters/DeviceToken.php`, `modules/Identity/Filters/DeviceRoutes.php`, `modules/Identity/Controllers/Api/DeviceController.php`, `modules/Identity/Tests/Support/DeviceTestCase.php`
- Modify: `modules/Identity/Services/{SignInService,ActiveProfile}.php`, `modules/Identity/Filters/RequireAccount.php`, `app/Filters/Csrf.php`, `app/Config/Filters.php` (alias `device`, first in `$globals['before']`, before `locale`; except `ping`, `stream/*`), `modules/Identity/Config/{Routes,Services}.php`, `modules/Identity/Controllers/Api/SessionController.php`, `modules/Identity/Tests/Support/IdentityTestCase.php` (`freshServices` also resets `clientContext`, `devices`)
- Test: `modules/Identity/Tests/DeviceApiTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `service('clientContext')`: `useDevice(Device $d): void`, `device(): ?Device`, `get(string $key): mixed`, `set(array $values): void`, `remove(string $key): void`, `renew(): void` (`renew` regenerates the session id; nothing for a device).
  - `SignInService::verifyCredentials(string $username, string $password, string $address): User` — same throttling and errors as `signIn`, banned account → `invalid_credentials`, no session.
  - `DeviceRoutes::isAnonymous(IncomingRequest $r): bool` — `POST api/v1/devices` (Tasks 4 and 6 add routes here).
  - `DeviceTestCase::bearer(string $token, string $method, string $path, ?array $body = null): TestResponse` — sends `Authorization: Bearer`, no session, no cookie, no CSRF.
- Routes: `POST api/v1/devices` `{username,password,name,platform}` → `201 {token, device:{id,name,platform,scope}, account:{id,username,role}}`, `Cache-Control: no-store`; `GET api/v1/devices` → `{data:[{id,name,platform,scope,created_at,last_used_at,current}], meta}`; `DELETE api/v1/devices/(:num)` → `204`, `404` for another account's.

- [ ] **Step 1: Write the failing tests**
  - `testSignInGivesATokenThatReadsMe`: `/me` has `device.scope = full`, `profile = null`, no `csrf_token`; response sets no cookie.
  - `testSignInIsThrottledLikeTheWeb`: 6th wrong password → `429 too_many_attempts` with `Retry-After`.
  - `testABadTokenNeverFallsBackToTheSession`: signed-in session plus `Authorization: Bearer nonsense` → `401 unauthenticated`.
  - `testBasicAuthorizationKeepsTheCookieSession`: session plus `Authorization: Basic eDp5` → `200`.
  - `testCookieRequestsStillNeedCsrf`: `POST api/v1/profiles` with session, no token header → `403 csrf_invalid`.
  - `testAStaleHeaderDoesNotBlockSigningInAgain`: `POST api/v1/devices` with a revoked token → `201`.
  - `testSelectedProfileBelongsToTheDevice`: two devices select different profiles; `/me` on each shows its own; a PIN profile locks after 1801 s idle (`403 profile_required` on `continue-watching`).
  - `testPasswordConfirmationIsPerDevice`: after `POST auth/confirm` on one, `isPasswordRecentlyConfirmed()` is false for the other (assert through a test request, or through the stored `state`).
  - `testLogoutRevokesOnlyThisDevice`; `testHtmlPagesDoNotAcceptTokens`: `GET /account` with a bearer token → redirect to `/login`.
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement.** `DeviceToken` acts only when the path is `api/…`, the header starts with `Bearer ` and the route is neither anonymous nor `api/v1/auth/login`; it then calls `devices->authenticate`, answers `401 unauthenticated` on null, else `clientContext->useDevice()`, `auth()->setAuthenticator('tokens')` and the authenticator's `login($user)`. `Csrf::before` returns early when `clientContext->device()` is set or the route is anonymous. `SignInService::currentUser/signOut/confirmPassword/isPasswordRecentlyConfirmed/revokeSessions` and `ActiveProfile` read and write through `ClientContext`; for a device `signOut` revokes it, `restoreRemembered` returns null and no profile cookie is set. Device state is saved with `devices->saveState`.
- [ ] **Step 4:** Run the new file, then the whole suite; expected PASS.
- [ ] **Step 5: Commit** `feat: authenticate API requests by device token`

### Task 3: The view scope

**Files:**
- Create: `modules/Identity/Filters/ViewScope.php`
- Modify: `modules/Identity/Filters/DeviceToken.php`, `modules/Identity/Controllers/Api/ProfileController.php`
- Test: `modules/Identity/Tests/ViewScopeTest.php`

**Interfaces:**
- Consumes: `Device::isView()`.
- Produces: `ViewScope::allows(string $method, string $path): bool`. Everything not listed is `403 forbidden`: `GET me`, `GET profiles`, `PATCH profiles/{id}`, `POST profiles/{id}/select`, `POST auth/logout`, `GET devices`, `DELETE devices/{id}`, `GET continue-watching|history|favorites|watchlist`, `GET titles/{id}/state|next`, `PUT|DELETE titles/{id}/watched|favorite|watchlist`, `POST playback`, `GET|DELETE playback/{id}`, `POST playback/{id}/seek`, `GET|POST files/{id}/subtitle-search`, `POST files/{id}/subtitle-downloads`, `GET subtitle-downloads/{id}` (all under `api/v1/`).

- [ ] **Step 1: Write the failing tests**
  - `testViewDeviceIsRefusedWhatIsNotListed`: `POST auth/confirm`, `POST profiles`, `DELETE profiles/{id}` → `403 forbidden`.
  - `testEveryRegisteredApiRouteIsDecided`: walk `service('routes')` for `api/v1/*`; each is in an expected allowed list or an expected refused list kept in the test, so a new route fails the test until someone decides.
  - `testViewDeviceChangesOnlyPlaybackPreferencesOfTheSelectedProfile`: `autoplay_next` → `200`; `name`, `pin`, `avatar`, `locale` → `403`; another profile → `403`.
  - `testViewDeviceUnlocksWithThePinOnly`: `{password}` → `403 forbidden`; `{pin}` → `200`.
  - `testViewDeviceRemovesOnlyItself`: `DELETE devices/{other}` → `403`.
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement** as listed. The field and own-device rules live in the controllers.
- [ ] **Step 4:** Run; expected PASS.
- [ ] **Step 5: Commit** `feat: view-only scope for paired and TV devices`

### Task 4: Pairing API

**Files:**
- Create: `modules/Identity/Database/Migrations/2026-12-17-000002_CreateDevicePairings.php`, `modules/Identity/Services/{PairingService,Pairing,PairingState}.php`
- Modify: `modules/Identity/Controllers/Api/DeviceController.php`, `modules/Identity/Config/{Routes,Services}.php`, `modules/Identity/Filters/DeviceRoutes.php`, `app/Config/Filters.php` (`account` except `api/v1/devices/pair*`), `modules/Identity/Language/{en,ro}/Identity.php`
- Test: `modules/Identity/Tests/PairingTest.php`

**Interfaces:**
- Consumes: `service('devices')->create(..., paired: true)`.
- Produces `service('pairing')`:
  - `start(string $name, string $platform, string $address): Pairing` — `Pairing { string $deviceCode; string $userCode; int $expiresIn; int $interval }`
  - `find(string $userCode): ?array{name: string, platform: string}`
  - `decide(User $account, string $userCode, bool $approve, string $address): bool`
  - `redeem(string $deviceCode, string $address): IssuedDevice|PairingState` — enum `PairingState: Pending, Denied, Expired`
- Routes (anonymous): `POST api/v1/devices/pair` `{name,platform}` → `201 {device_code,user_code,verification_url,expires_in,interval}` where `verification_url` = `site_url('pair')`; `POST api/v1/devices/pair/token` `{device_code}` → `200` as in Task 2 | `202 {"status":"authorization_pending"}` | `403 access_denied` | `410 expired`.

- [ ] **Step 1: Write the failing tests**
  - `testApprovedCodeGivesOneViewToken`: pending → approve → `200` scope `view` → same code again `410 expired`.
  - `testTwoRedemptionsIssueOneToken` (call `redeem` twice on an approved pairing; one `IssuedDevice`).
  - `testRefusedAndExpiredCodes`: refusal → `403 access_denied`; after 601 s → `410`, and `decide` returns false.
  - `testUserCodeIsForgiving`: `find` accepts lower case, spaces, no hyphen.
  - `testCodesAreStoredHashed`; `testStartIsRateLimited`: 11th start from one address within 600 s → `429`; no more than 100 live pairings → `429`.
  - `testPairingNeedsNoSessionAndNoCsrf`.
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement.** Codes from `random_int` / `random_bytes(32)`, stored as SHA-256. `start` deletes expired rows first. `redeem` deletes the approved row and creates the device only when exactly one row was deleted. Wrong user codes: 10 per account per 300 s, then `too_many_attempts`. Polls: 120 per address per minute. Audit `device.pairing_approved` / `device.pairing_denied`.
- [ ] **Step 4:** Run; expected PASS.
- [ ] **Step 5: Commit** `feat: pair a device with a code`

### Task 5: Web pages — approve and remove

**Files:**
- Create: `modules/Identity/Controllers/{PairController,DeviceListController}.php`, `modules/Identity/Views/pair.php`
- Modify: `modules/Identity/Config/Routes.php`, `modules/Identity/Controllers/LoginController.php`, `modules/Identity/Filters/RequireAccount.php`, `modules/Identity/Views/account.php`, `modules/Identity/Controllers/AccountController.php`, `modules/Admin/Controllers/UserController.php`, `modules/Admin/Views/user.php`, `modules/Admin/Config/Routes.php`, language files
- Test: `modules/Identity/Tests/PairPageTest.php`, `modules/Admin/Tests/UserDevicesTest.php`

**Interfaces:**
- Consumes: `service('pairing')`, `service('devices')`.
- Routes: `GET /pair?code=` (form; with a known code shows name, platform, *Approve* / *Refuse*), `POST /pair` (`code`, `action` = `approve`|`deny`), `POST /account/devices/(:num)/delete`, `POST /admin/users/(:num)/devices/(:num)/delete` (password confirmation, as the other account actions).

- [ ] **Step 1: Write the failing tests**
  - `testApproveFromTheBrowser` (then `redeem` returns a device of that account); `testNoProfileIsNeeded`; `testPostNeedsCsrf`.
  - `testSignedOutVisitReturnsToPairAfterSignIn`: `GET /pair?code=ABCD-EFGH` → `/login` → sign in → redirect to `/pair?code=ABCD-EFGH`. Only `/pair` is remembered; no other address.
  - `testAccountPageListsAndRemovesItsDevices` (another account's id → not removed).
  - `testAdministratorRemovesADeviceWithPasswordConfirmation`; a member is refused.
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement** following `AccountController` and `UserController::change`. The page warns that the device will see this account's libraries. Validate the remembered `code` against the user-code alphabet before storing it.
- [ ] **Step 4:** Run; expected PASS. Check `/pair` and the account page in the browser, in both languages.
- [ ] **Step 5: Commit** `feat: approve and remove devices on the web`

### Task 6: Playback grants, CORS and `/server`

**Files:**
- Create: `app/Filters/ApiCors.php`, `app/Controllers/ServerInfo.php`
- Modify: `modules/Playback/Services/WebSession.php`, `modules/Playback/Config/Events.php`, `app/Config/{Filters,Routes}.php`, `modules/Identity/Filters/DeviceRoutes.php`
- Test: `modules/Playback/Tests/DeviceGrantTest.php`, `tests/feature/ApiCorsTest.php`

**Interfaces:**
- Consumes: `service('clientContext')`, event `device.revoked`.
- Produces: `WebSession::ofDevice(int $deviceId): string` = `hash('sha256', 'device:' . $deviceId)`; `of()` and `remember()` return it for a device request and set no cookie. `GET api/v1/server` (anonymous) → `{"product":"pms","api":1}`.

- [ ] **Step 1: Write the failing tests**
  - `testADevicePlaysWithItsToken`: `POST playback` with a bearer token → `201`, no cookie, `/stream` URL answers.
  - `testRevokingADeviceStopsItsStreamsOnly`: two devices play; revoke one → its stream URL refused, the other plays; a browser session's stream also plays.
  - `testPreflightNeedsNoSignIn`: `OPTIONS api/v1/me` → `204` with `Access-Control-Allow-Origin: *`, `Access-Control-Allow-Headers: Authorization, Content-Type, Accept-Language`, `Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS`, no `Access-Control-Allow-Credentials`.
  - `testErrorsCarryCorsHeaders` (the `401`); `testPagesCarryNone` (`/login`).
  - `testServerAnswersAnonymouslyWithoutAVersion`.
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement.** Add `$routes->options('api/(:any)', ...)` answering `204`. Register `ApiCors` in `$required['after']` so refusals from before-filters get the headers; `OPTIONS api/*` and `GET api/v1/server` join the anonymous exceptions.
- [ ] **Step 4:** Run the whole suite; expected PASS. With the stack up, `curl -i -X OPTIONS http://localhost:8080/api/v1/me` shows the headers (Nginx passes the preflight to PHP).
- [ ] **Step 5: Commit** `feat: device playback, API CORS and server check`

### Task 7: Documents

**Files:** Modify `docs/API.md` (device and pairing endpoints, bearer authentication, scopes, CORS, `/server`), `docs/SECURITY.md` (tokens, scopes, pairing limits, new anonymous routes), `docs/DATABASE.md` (`devices`, `device_pairings`), `docs/ARCHITECTURE.md` (ADR-20; "token authentication added" in §8), `docs/REQUIREMENTS.md` (§5: native apps are served by the API; the apps stay out of scope), `TASKS.md`, `CHANGELOG.md`.

- [ ] **Step 1:** Write the changes from what was built, not from this plan.
- [ ] **Step 2:** `docker compose exec php vendor/bin/phpunit` → all pass.
- [ ] **Step 3:** One real round trip against the running stack: pair with `curl`, approve in the browser, call `/api/v1/me`, remove the device, get `401`.
- [ ] **Step 4: Commit** `docs: device authentication`
