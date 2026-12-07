# Release readiness

Assessment of 2026-12-07 for the code at the head of branch `feature/release-polish` (on top of `main` at `5e0600f`). It reports what was run and seen, and what was not.

**Verdict: NOT READY.** No defect found in this pass blocks daily use on a home network, but the evidence does not cover enough of the product to call it ready for a public release. The blockers are listed under [Release blockers](#release-blockers).

## Executive summary

The interface already followed one design (graphite surfaces, amber accent, own icon sprite, English and Romanian) across every screen that exists. This pass audited all of those screens in a real browser, fixed what the audit found, and measured what could be measured honestly in the environment available.

Not built, and therefore not designed: casting (phase 7), a web setup wizard for the first account, and any artwork test against real TMDB data. These are not hidden behind fake controls; the casting remote exists only in the `/preview` pages, which are off by default.

## Design improvements made in this pass

- **Large screens and televisions.** Before, a 3840 px display showed a 1320 px column of 16 px text. Now the root size grows with the screen (125% from 1920 px, 175% from 2560 px, 225% from 3200 px) and the content is up to 88 rem wide, so 4K shows the laptop layout, larger. Focus outlines scale with it.
- **Arrow-key navigation between title cards** (`public/assets/js/spatial-nav.js`), checked on the movie grid with real key presses: right, down (to the card below in an 8-column grid), left, up. It acts only while a card has focus.
- **Tablet navigation.** At 768 px the top bar wrapped "TV Shows" and "My List" onto two lines. The top bar now appears from 992 px; tablets use the bottom bar.
- **Target size (WCAG 2.2, 2.5.8).** Top navigation links, the activity indicator, row links, the "Correct" link and checkboxes were 16–21 px high; all are now at least 24 px. On touch screens buttons and fields are at least 44 px.
- **Contrast.** Destructive link text ("Remove folder", "Delete library") measured 3.69:1 in the dark theme; it now passes in both themes.
- **First run.** An empty Home shows an administrator three steps (add a library, wait for the scan, play) with a button to the library picker and one to the health page; other accounts see the plain empty text. English and Romanian.
- Earlier in the same effort (pull request 7, merged, and 13, open): library, admin and catalog pages and the error pages were brought to the same design.

## Implemented functionality

Only what is described above. Nothing was added that does not work: the setup panel links to existing pages, and the arrow keys do not change anything when no card is in that direction.

## Performance

### Optimization made

Nginx now compresses static files under `/assets/` (CSS, JavaScript, SVG) and leaves pages uncompressed (a page carries a form token, which compression would expose to the BREACH attack). Measured with `curl` against the Docker stack, gzip requested:

| File | Before | After |
|---|---|---|
| `bootstrap.min.css` | 232,360 B | 31,862 B |
| `bootstrap.bundle.min.js` | 80,669 B | 24,056 B |
| `app.css` | 26,048 B | 5,672 B |
| `icons.svg` | 3,224 B | 988 B |
| `hls.min.js` (player page only) | 623,915 B | 192,527 B |

First load of the CSS, script and icons: about 342 KB before, about 62 KB after. The security headers and `Cache-Control: no-cache` are unchanged on those responses, and an unknown asset still answers 404.

### Browser measurements

Conditions: Chromium in the Claude desktop browser pane; Docker Desktop on a Windows PC that was at the same time running other containers and test suites; `CI_ENVIRONMENT=production`; signed in as an administrator; a library of 240 movies and 4 shows (288 small test videos, 48 episodes, no artwork); one page load each, values from `PerformanceObserver` and the Navigation Timing API. These are single samples, not medians, and the host load makes them noisy: the same page ranged from 1.1 to 4.3 s LCP between loads.

| Viewport | Pages | LCP | CLS | Horizontal overflow |
|---|---|---|---|---|
| 360 px | 15 pages: Home, Movies, a movie, a show, Search, My List, library, Jobs, Health, Settings, Accounts, profiles, About, player | 0.63–1.08 s | 0–0.002 | none |
| 768 px | Movies, a movie | 1.16–1.41 s (one load 4.3 s) | 0 | none |
| 1024 px | Home, Movies | 1.05–1.37 s | 0 | none |
| 1440 px dark | Home, Movies (page 1 and 3) | 1.18–1.44 s (first load of Home 2.86 s) | 0.002 | none |
| 1440 px light | Home, Movies, a show, library, Health, Jobs, player | 1.25–2.52 s | 0 | none |

- **LCP target (2.5 s):** met in all but two loads; both were on a loaded host and came back under the target when repeated. Not a result for a real server.
- **CLS target (0.1):** met, at most 0.002.
- **INP target (200 ms):** **not measured.** No tool here produces INP; interactions (typing in search, card focus, opening menus) were used but not timed.
- **DOM size:** 93–781 elements per page (Movies page of 60 cards: 751).
- **Transfer per page:** 10–74 KB once the shared files are cached; 12–22 requests.
- **Server time:** `/ping`, which runs the framework and nothing else, took 170–220 ms in this stack, and a login page about 330 ms. Almost all of that is reading PHP files over the Windows bind mount (9p), as already noted in [DEPLOYMENT](docs/DEPLOYMENT.md#browsing-speed-nfr-04), where pages were measured at 27–232 ms with the code on a Linux volume and 20,000 files. No new server-side measurement of a representative server was made. `spark optimize` (CodeIgniter's config and locator cache) was tried; it did not help here and the command stops the dev packages being installed, so it is not recommended without a deploy-time check **(validate)**.
- **Large libraries:** the 20,000-file result in DEPLOYMENT is the only large-library evidence; this pass used 288 files.
- **Scanning while browsing:** 240 files were scanned in 23 s while pages were being measured; no page failed. Not measured under transcoding.

## Security

No code change in this pass touched authentication, authorization or playback grants. Reviewed or observed:

- All screens visited required a session; media was only fetched through a grant token (`/stream/pmsg_…`), whose token the Nginx log redacts (existing, tested).
- The only change to the web server is the compression block. It repeats the security header include (Nginx does not inherit `add_header` into a block that has its own), and pages stay uncompressed.
- No new route, no new input, no new dependency.

**Not done:** a penetration test, a dependency audit beyond CI, a check of CSRF on every form by hand (the existing tests cover the account, profile, library and admin forms).

## Screens and workflows tested

In the browser, with the checks above (overflow, target size, contrast, image alternatives, form labels, heading order, duplicate ids, unnamed buttons):

Sign in, profile choice, Home, Movies (page 1 and 3), Shows, a movie, a show, Search, My List, library list, a library, Jobs and scans, Health, Settings, Accounts, About, the player (direct play of an H.264/AAC MP4: starts, shows the time, loads audio and subtitle menus), the 404 page, at 360, 768, 1024, 1440 (dark and light), 1920 and 3840 px (screenshots at 1920 and 3840 were inspected).

Findings that were fixed are listed above. Remaining automatic findings: none at 1440, 1024, 768 and 360 px on the pages re-checked after the fixes (Home, Movies, a movie, a show, a library, Health, Jobs, player).

### Not tested

- A television browser, a real phone, Safari, Firefox, Edge.
- Screen reader use; a complete keyboard-only pass (arrow keys between cards and the existing player shortcuts were not both exercised end to end).
- Playback of anything but H.264/AAC MP4: no remux, transcode, subtitle or audio-track switching run in this pass (see [STREAMING](docs/STREAMING.md#web-player-t64) for the earlier matrix).
- Real artwork: no TMDB token was available, so every poster is the fallback tile.
- Empty and error states of every page; the new first-run panel is covered by a feature test but was not seen in the browser.
- Network interruptions, unreadable files, a server restart during playback.
- Casting: not built.

## Automated tests

Run on 2026-12-07 in the Docker development stack (PHP 8.4, PostgreSQL 18), alone on the test database, after all changes of this pass:

- **Full suite: 1,092 tests, 5,727 assertions, 0 failures, 1 skipped** (18 min 38 s on the loaded host). The skipped test is reported by PHPUnit without a reason in its summary; see the `markTestSkipped` calls in `tests/` and `modules/`.
- New in this pass: a test that an empty Home guides an administrator and not other accounts, and the Romanian completeness test now covers the Browse, Admin, Catalog, Metadata and Library strings as well.
- The continuous integration run on the pull request is the second check on a clean runner. Static analysis and the coding standard were not run locally in this pass.

## Remaining limitations

- No web setup for the first account: it is created with `spark pms:user:create` (see [DEPLOYMENT](docs/DEPLOYMENT.md)). A web wizard would be an unauthenticated route, which the security rules do not allow without an explicit decision.
- No casting (phase 7); the mini bar and remote are shown only in the design preview.
- Static files are revalidated on every page load (`no-cache`, 304); a deployment takes effect at once, but a visit makes about ten conditional requests. Versioned file names would remove them; not done.
- The review and file correction pages have no administration menu, because `Catalog` and `Metadata` may not depend on the `Admin` module's view.
- No mixed-language fallback beyond English and Romanian.

## Known issues

- One `502` was logged by the browser while the PHP container was restarted during testing; it did not recur.
- `zend.assertions` is on in the development PHP image; a production image should set it to `-1` (check `php.ini` on the real server).

## Release blockers

1. Playback is verified only for H.264/AAC MP4 in one browser in this pass; the matrix in STREAMING is open for Chrome, Firefox, Safari, Edge and Android.
2. No measurement on a representative server and no INP result.
3. No test with real artwork and metadata.
4. No keyboard-only, screen reader or television pass.
5. First-run requires the command line.

## Verdict

**NOT READY.** The interface is consistent and fast in the conditions tested, but items 1 to 4 above are unverified rather than known to fail.
