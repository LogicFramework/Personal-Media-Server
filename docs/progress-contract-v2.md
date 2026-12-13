# Progress: accounts, sharing and multiple servers (contract revision 2)

Working record of the revision-2 work on the server. Dates are 2026-12-13. Nothing is committed, pushed
or deployed; all changes are in the working tree. Status words are used strictly:

- **Implemented**: the code exists.
- **Verified**: a test or a run on a real isolated server showed it working (the evidence is named).
- **Failed**: it was tried and did not work (none left open; see "Found and fixed").
- **Unverified**: not tried, or tried only partly.

Contract: [`mobile-contract-v2.md`](mobile-contract-v2.md), revision 2; schemas in
[`contracts/mobile-v2/schemas/`](contracts/mobile-v2/schemas), sanitized examples in
[`contracts/mobile-v2/examples/`](contracts/mobile-v2/examples), index in
[`contracts/mobile-v2/index.json`](contracts/mobile-v2/index.json). Isolated setup for the Android app:
[`contracts/mobile-v2/integration-setup.md`](contracts/mobile-v2/integration-setup.md).

## Implemented and verified

| Area | Evidence |
|---|---|
| Server marker `GET /api/v1/server` (capabilities, instance ID, login methods, CAPTCHA, mail state); 426 for a client that needs a newer contract | `ContractV2Test`; two live servers answered with different `instance_id` |
| Contract documents match real responses (examples against schemas, no secrets in examples, real responses against schemas) | `ContractV2Test` |
| Invitation-only admission; no public sign-up; first administrator by setup code | live: member joined only through an invitation; `LoginCodeTest`, `AdmissionFlowsTest` |
| Email codes: six digits with leading zeros, 15 min, single use, 5 guesses, 60 s resend, resend invalidates, keyed-hash verifier, same answer for unknown addresses | `LoginCodeTest` (9), live: unknown address got the same shape and no mail |
| Invitations: preview consumes nothing; last use goes to the first verifier; re-acceptance is idempotent; expiry and revocation; named invite only for that address; a link never restores a suspended member | `AdmissionFlowsTest`; live: a link with one use, scanner-style views and two codes started, only the first confirmation was admitted (`uses` = 1) |
| Accept and sign in in one operation (no session from the invitation itself) | live: `verify` returned account and credentials in one call |
| Browser sign-in lasts six calendar months, enforced on the server; other account's session refused | `AdmissionFlowsTest`; live: session row `expires_at − created_at` = 182 days |
| App credentials: one-hour access token, rotating refresh token, conflict window, reuse ends the device, device limit | `AdmissionFlowsTest`; live: rotation, old access token 401, old refresh `refresh_conflict` |
| Native browser sign-in with PKCE S256, explicit approval, polling, credentials once, suspended member cannot approve | `AdmissionFlowsTest` (3 tests); live in Chrome: `/app-signin` showed the approval page, a wrong verifier was refused (`pkce_mismatch`) and ended the attempt, the right one returned the credentials once with the state, the second poll was 410 |
| Suspension and access end date stop browser, app and playback | `AdmissionFlowsTest`, `GrantScopeTest` |
| Grants: all (including later libraries), library, movie, series, collection (including later additions); merge; deny by default; revoke; expiry; disabled library hides granted titles; admin sees all | `GrantScopeTest` (11) |
| One policy in the catalog: filtering happens in SQL before pagination for browse, search, collections, counts, title detail, episodes and playback access | `GrantScopeTest` and the existing Browse, Catalog, Activity and Playback suites rewritten to grants |
| Member limits: simultaneous streams (Direct Play included), highest quality, transcoding; retries of the same file cost no slot; an abandoned stream frees its slot after the idle window | `MemberLimitsTest` (6) |
| Per-instance SMTP (host, port, encryption, user, protected secret, sender, test delivery) and reCAPTCHA v2 (fails closed) | live: test message captured, invitation mail sent from the instance's own sender, CAPTCHA required on the API, server-side check reached Google, login page shows the widget with the strict CSP |
| CAPTCHA wrong answer, outage, missing token; mail outage; host-only recovery (one use, 15 minutes, administrators only) | `AdmissionFlowsTest` |
| Migration refuses (before any write) when an account has several profiles; migrates a clean database | `MigrationRefusalTest`; live: both fresh databases migrated |
| Two isolated servers A and B, same email, overlapping IDs | live: both servers have `ana@smoke.test` as user 2; A's access and refresh tokens are refused by B; `uses` and members differ |
| Web server list: add, rename, switch, remove; stored per browser; only name, address and selection | live: entry added, `localStorage` holds no secret; `tests/js/servers-store.test.mjs` (5) |
| Member web sign-in with an emailed code in the user's Chrome; member gets 403 on administration, 200 on account and server list | live in Chrome |
| Admin UI: invitations (review before create), members, member detail (effective access, grants, limits, sessions), mail and security | live in English desktop and Romanian desktop and mobile; screenshots below |
| Members cannot reach administration | live: 403 on `/admin`, `/admin/members`, `/admin/invitations`, `/admin/mail` |
| Profile selection, PIN and administrator account creation removed (UI, API, routes, tests) | rewritten and deleted tests listed in the test-suite section |

## Found and fixed during verification

1. `Invitations::create` read `$in['max_uses']` when the key was absent (a link created without an explicit limit): fixed, covered by `AdmissionFlowsTest`.
2. `PlaybackAccess::mark()` read the removed PIN hash and threw on every playback: fixed (by the test-repair pass).
3. `ModuleFileLocator` did not list the new module, so its services, routes and events were silently not found: fixed, guarded by `tests/feature/ModuleFileLocatorTest`.
4. Settings keys with three segments collided in the settings library: renamed to two-segment keys.
5. A service named `grants` collided with Playback's: renamed `accessGrants`.
6. `GET /servers` returned 404 (controller resolved in the wrong namespace): fixed, covered by `ServersPageTest`. Found only by opening the page.
7. The account page showed Shield's placeholder address (`…@pms.invalid`) instead of the verified email: fixed.

## Tests

| Run | Result |
|---|---|
| Baseline, clean `HEAD` worktree, full suite | 1638 tests, 1 failure (`PairingTest::testPollingIsRateLimited`, already failing) |
| After the repair pass (before the last small edits) | 1619 tests, 11565 assertions, 1 failure (a UI-strings test on a mail view), fixed afterwards; `tests/` re-run green |
| `modules/Access/Tests` + `modules/Identity` | 162 tests, 0 failures after correcting the `/servers` page test (it looked for the script name in the HTML; `app.js` loads it) |
| Final full run (2026-12-13) | 1648 tests, 11715 assertions, 0 failures, 11 skipped, 28 min. It started before `ServersPageTest` and the last two small fixes, which were run separately |

Test-suite changes: tests of removed behavior were deleted (profile selection, PIN, administrator account creation, ownership and sharing visibility); the intent of the others was kept and moved to accounts and grants. Test support gained `restrictTo()`, `grantLibrary()` and `revokeLibrary()`. The count is lower than the baseline because of those deletions.

Commands (from the repository root; only one phpunit may run at a time because the test database is one file):

```powershell
docker compose run --rm --no-deps -T php vendor/bin/phpunit --no-progress modules/Access/Tests
docker compose run --rm --no-deps -T php vendor/bin/phpunit --no-progress
node --test tests/js
```

## Unverified or not done

- **Real playback on the new stack**: no library was scanned and no file played on servers A and B (no worker, no synthetic media). Playback, quality and stream limits are covered by PHP tests only. Subtitles, Cast, HLS manifests, range requests, artwork and background jobs use the same catalog access checks as the pages; they were **not** each exercised with a member who has a narrow grant. Run a scan with synthetic media and a member limited to one title before release.
- **TV pairing** with a real device, **the Android app**, and **a real SMTP provider or real reCAPTCHA keys** were not used. reCAPTCHA ran with Google's published test keys only, which accept every token, so a failing real challenge was tested with a fake client only.
- **Romanian**: reviewed in the administration pages on screen; the logged-out pages follow the browser language and were not seen in Romanian. A string check (`UiStringsTest`) covers missing keys.
- **Screenshots**: taken in a browser pane (English desktop, Romanian desktop and mobile, English mobile for sign-in and the server list). They were not exported as files; the tool keeps them in the session. Retake before release if files are needed.
- **Issued URLs and grant invalidation**: how long a signed artwork or stream address stays valid after a grant is revoked is not documented in this record (playback sessions are re-checked on every request; signed artwork addresses were not re-checked).
- **Library ownership**: a member who creates a library does not get a grant to it, so cannot see it until an administrator grants it (members cannot manage libraries; the 403 is intended). A member who disables a library they own cannot see it to re-enable it.
- **PostgreSQL import** would refuse a database with profile data; per the owner's notes PostgreSQL data is not needed. The importer was updated only to list the new migrations.
- **Flash message after changing language** is shown in the previous language once.
- **Updater**: no destructive reset logic exists. A database with several profiles per account stops at the migration with backup and recovery instructions.
- The existing `PairingTest::testPollingIsRateLimited` failed in the baseline; it passed in the repair run. It was not investigated.

## Handoff to the next step

1. Run the full suite, then `docs/contracts/mobile-v2/integration-setup.md` for the Android integration.
2. Scan synthetic media on an isolated server and exercise a narrow-grant member against: artwork, search, history, subtitles, Cast, manifests and ranges.
3. (done in Chrome on 2026-12-13) native flow; repeat with the real Android app.
4. Decide on library creation by members (grant on create, or keep administrators only).
5. Retake screenshots as files for release notes.
