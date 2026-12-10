# Client API stage 2 (viewing) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An app with a device token can show the home screen, browse, search, open titles and collections with their pictures, and remove a title from *Continue*, from an API described in `docs/openapi.yaml`.

**Architecture:** New JSON controllers in `Modules\Browse\Controllers\Api` call the services the web pages call (`HomeContent`, `TitleList`, `TitlePages`, `SearchResults`, `CollectionPages`) and a presenter turns their objects into JSON. Pictures are `/artwork/{signed}` addresses, served without a sign-in and re-checked against library visibility on every request. A test compares the registered routes with `docs/openapi.yaml`.

**Tech Stack:** PHP 8.4 and 8.3, CodeIgniter 4.7, Shield 1.5, SQLite, PHPUnit, Nginx.

**Spec:** `docs/superpowers/specs/2026-12-10-client-api-design.md` (§6, §5 CORS, §8, §9).

## Global Constraints

- `declare(strict_types=1)`, PSR-12, typed properties and returns; thin controllers, logic in services.
- All user-visible text through `lang()`, with `en` and `ro`.
- No new dependency (`composer.lock` holds no YAML parser; do not add one). No schema change is needed.
- The new controllers call the services the web pages call; same visibility and filtering rules; hidden objects are `404`.
- Web pages and the existing cookie-session API behave as before.
- JSON per `docs/API.md`: `snake_case`, ISO 8601 UTC, durations in milliseconds, `?page=1&per_page=50` (max 200), `{ "data", "meta": { "page", "per_page", "total" } }`, `application/problem+json`. Where API.md's unbuilt filters differ from the web lists, the web lists win.
- Every new `/api/v1` route needs a selected profile (route filter `profile`), is allowed to `view` devices (`ViewScope` and the lists in `ViewScopeTest`) and is described in `docs/openapi.yaml`.
- No filesystem path in any response; a file's `name` is its base name, as the web shows it.
- Image fields are signed relative addresses `/artwork/{signed}` or `null`.
- Run tests with `docker compose exec -T php vendor/bin/phpunit <path>` (Git Bash: prefix `MSYS_NO_PATHCONV=1`). The full suite takes about 20 minutes: run it in the background.
- **Before every commit** run both and fix what they report (CI failed on these once): `docker compose exec -T php composer cs` and `docker compose exec -T php composer analyse`. Do not add to `phpstan-baseline.neon`.
- Commit after each task on a branch `feat/client-api-stages-2-3`; never push unless the owner asks.
- Never print `.env` or any other secret.

## Review Focus

- A page past the end (an app scrolling on): `data` is empty, never the last page again, which the web's clamping would give. Task 3.
- A server without `encryption.key` (the development stack may have none): image fields are `null`, everything else answers, `/artwork` is `404`. Tasks 2 and 3.
- A picture address whose account was disabled or lost the library after signing: `404`. Task 2.
- Array or oversized parameters (`?q[]=a`, `?kind[]=movie`, a 30-digit id): ignored, `422` or `404`, never `500`. Task 3.
- A title in a disabled library: listed and opened as on the web, with `enabled: false` and nothing to play. Task 4.

---

### Task 1: API description, route coverage and `Retry-After`

**Files:**
- Create: `docs/openapi.yaml`, `modules/Identity/Tests/Support/ListsApiRoutes.php`, `tests/feature/OpenApiTest.php`
- Modify: `modules/Identity/Tests/ViewScopeTest.php` (use the trait), `app/Filters/ApiCors.php`, `tests/feature/ApiCorsTest.php`, `docs/API.md` (CORS paragraph and a line on `openapi.yaml`)

**Interfaces — Produces:**
- Trait `Modules\Identity\Tests\Support\ListsApiRoutes::apiRoutes(): list<string>` — `ViewScopeTest::apiRoutes()` moved unchanged (`"GET api/v1/titles/{id}/state"`, sorted).
- `docs/openapi.yaml`: OpenAPI `3.1.0` **written as JSON** (valid YAML 1.2, two-space indented), so tests read it with `json_decode`. `info`, `components.securitySchemes` (`deviceToken`: http bearer; `session`: cookie), `components.schemas` (at least `Problem`, `Meta`, `Account`, `Device`, `Profile`, `TitleRef`), and one operation for each of the 35 existing method and path pairs (every `ViewScopeTest` constant except the `OPTIONS` entry), taken from `docs/API.md` and the controllers. Paths are written `/api/v1/...` with `{id}` for every route placeholder.
- Each operation has a unique `operationId`, `summary`, `responses`, its parameters and request body. The five anonymous ones have `"security": []`.
- **Adding a route later (stage 3 too):** add the method under its path, with its schemas; `OpenApiTest` names any route still missing. Add the route to `ViewScopeTest`'s `ALLOWED` or `REFUSED` as well.

- [ ] **Step 1: Write the failing tests**
  - `OpenApiTest::testItIsOpenApi31`: decodes; `openapi` starts with `3.1`; `info.title` and `info.version` are not empty.
  - `testEveryApiRouteIsDescribedAndNothingElse`: `assertSame($registered, $described)` where `$registered` is `apiRoutes()` without `OPTIONS …` and `$described` is `"METHOD path"` (leading slash removed, sorted) of every operation whose path starts with `/api/`.
  - `testOperationsAreComplete`: every operation has `operationId`, `summary`, `responses`; ids are unique; the operations with `security === []` are exactly the five anonymous ones.
  - `testEveryReferenceResolves`: walk the document; each `$ref` starting `#/` leads to an existing node.
  - `ApiCorsTest::testRetryAfterIsReadable`: `GET api/v1/me` (401) has `Access-Control-Expose-Headers: Retry-After`; `GET login` has none.
- [ ] **Step 2:** Run `tests/feature/OpenApiTest.php` and `tests/feature/ApiCorsTest.php`; expected FAIL (file missing; header empty).
- [ ] **Step 3: Implement.** `ApiCors::after` sets `Access-Control-Expose-Headers: Retry-After` on every response it covers. Write the description. In API.md remove "`Retry-After` is not exposed to cross-origin scripts".
- [ ] **Step 4:** Run both files and `modules/Identity/Tests/ViewScopeTest.php`; expected PASS.
- [ ] **Step 5: Commit** (after `cs` and `analyse`) `feat: describe the API and expose Retry-After`

### Task 2: Signed artwork addresses

**Files:**
- Create: `modules/Metadata/Services/Artwork/{ArtworkSignature,ArtworkAccess}.php`, `modules/Metadata/Controllers/ArtworkController.php`, `modules/Metadata/Tests/{ArtworkSignatureTest,SignedArtworkTest}.php`, `modules/Browse/Tests/Support/ApiTestCase.php`
- Modify: `modules/Catalog/Services/{Artwork,NoArtwork}.php`, `modules/Metadata/Services/Artwork/TitleArtwork.php`, `modules/Metadata/Controllers/ImageController.php`, `modules/Metadata/Config/{Routes,Services}.php`, `app/Config/{Routes,Filters}.php`, `app/Filters/ApiCors.php`, `app/Log/RedactingFileHandler.php`, `deploy/nginx/{pms-http,pms}.conf`, `tests/feature/{LogRedactionTest,ApiCorsTest}.php`, `docs/openapi.yaml`, `docs/{SECURITY,DEPLOYMENT,ARCHITECTURE,API}.md`

**Interfaces — Produces:**
- Value format `pmsa_<imageId>_<accountId>_<expires>_<hmac>`: `hmac` is hex `hash_hmac('sha256', "artwork|{$imageId}|{$accountId}|{$expires}", config(Encryption::class)->key)`; `expires` = `(intdiv($now, 86400) + 2) * 86400` (24–48 h left); `$now` from `Time::now()`.
- `service('artworkSignature')`: `sign(int $imageId, int $accountId): ?string` (null when the key is empty), `verify(string $value): ?array{image: int, account: int, expires: int}` (null for a wrong shape, wrong signature (`hash_equals`), `expires <= now`, or no key).
- `service('artworkAccess')`: `find(Actor $actor, int $imageId): ?ArtworkFile` (the rule of `ImageController::mayShow` plus the stored-file check, moved here), `forAccount(int $accountId, int $imageId): ?ArtworkFile` (null when the account is missing or banned, as `PlaybackAccess::check`; the administrator role is read now).
- `Artwork::signed(string $address, int $accountId): ?string` — takes an address `urls()`/`collectionUrls()` returned (`/images/N`) and gives `/artwork/{value}`; null for anything else. `NoArtwork` returns null.
- `GET|HEAD artwork/(:segment)` → `200` with `Content-Type`, `X-Accel-Redirect`, `Cache-Control: private, max-age=min(86400, expires - now)`; every failure is a **returned** `404` response (not an exception, so the CORS after-filter runs). `OPTIONS artwork/(:any)` → `204`. `artwork/*` is excepted from `account`, `locale`, `csrf` and `toolbar`; an `Authorization` header is not looked at. `/images/{id}` is unchanged.
- `ApiTestCase extends BrowseTestCase`, `use SendsDeviceRequests`: `setUp` sets `config(Encryption::class)->key = str_repeat('k', 32)`; `freshServices` also resets `settings`, `artworkSignature`, `artworkAccess`; `device(User $account, string $platform = 'webos'): string` (token with that account's main profile selected); `picture(int $titleId, string $kind): int` and `collectionPicture(int $collectionId, string $kind): int` (a 1×1 PNG written with `service('artworkStore')->write()`, an `images` row, and for a title `metadata_status = matched`); `assertDocumented(array $object, string $schema): void` (`assertEqualsCanonicalizing` of its keys with the schema's `properties` in `docs/openapi.yaml`).

- [ ] **Step 1: Write the failing tests**
  - `ArtworkSignatureTest`: `testExpiryIsADayBoundaryBetween24And48Hours` (at `00:00:00` and `23:59:59` UTC: `expires % 86400 === 0`, `86400 < expires - now <= 172800`); `testTamperingAnyPartFails` (image, account, expires, last hex digit); `testExpiredFails` (travel to `expires`); `testNoKeyMeansNoAddress`.
  - `SignedArtworkTest` (no session, no cookie): `testASignedAddressDeliversThePicture` (`200`, `X-Accel-Redirect` starts `/_cache/artwork/`, no cookie set, `Access-Control-Allow-Origin: *`); `testAnotherLibrarysPictureIs404` (ana's signature for a title and for a collection of bob's); `testAccessIsCheckedAgain` (signed, then `accounts->disable` → `404`; signed, then the library unshared → `404`); `testBadValuesAre404WithCors`; `testPreflightNeedsNoSignIn`; `testImagesStillNeedsASession` (`GET images/{id}` without session → redirect).
  - `LogRedactionTest`: `/artwork/pmsa_1_2_3_ab`, `/index.php/artwork/pmsa_…`, `/artwork/pmsa_…?x=pmsa_…` are logged by the `$pms_log_uri` map with everything from `pmsa_` on replaced by `[redacted]`; `RedactingFileHandler` removes `pmsa_…`; the `$pms_cors_origin` map has `"~^/artwork/" "*"`.
- [ ] **Step 2:** Run `modules/Metadata/Tests/SignedArtworkTest.php`, `ArtworkSignatureTest.php`, `tests/feature/LogRedactionTest.php`; expected FAIL.
- [ ] **Step 3: Implement.** `ApiCors` covers `api/…` and `artwork/…`. Nginx: a `pmsa_` rule in `$pms_log_uri` after the `pmsg_` one, `/artwork/` in `$pms_cors_origin` (headers PHP sends are dropped on `X-Accel-Redirect`), and `location ^~ /artwork/` in `pms.conf` like the `/stream/` one with `error_log /dev/null`. `OpenApiTest` gains `testArtworkIsDescribed` (`/artwork/{signed}` `get`, `security: []`).
- [ ] **Step 4:** Run `modules/Metadata` and `tests/feature`; expected PASS. Run `docker compose exec -T nginx nginx -t` (expected `test is successful`), then `docker compose exec -T nginx nginx -s reload`.
- [ ] **Step 5: Documents.** SECURITY: signed picture addresses (what the signature covers, day-rounded expiry, re-checked visibility, whoever holds the address sees that one picture until then even after a password change, redaction in the access log). DEPLOYMENT: pictures for apps need `encryption.key` (the all-in-one image generates it). ARCHITECTURE: artwork delivery in §4. API: `/artwork/{signed}` and CORS.
- [ ] **Step 6: Commit** `feat: signed artwork addresses`

### Task 3: Libraries, title lists and filter choices

**Files:**
- Create: `modules/Browse/Controllers/Api/{CatalogApiController,LibraryController,TitleController}.php`, `modules/Browse/Services/ApiPresenter.php`, `modules/Browse/Tests/TitleListApiTest.php`
- Modify: `modules/Browse/Config/{Routes,Services}.php`, `modules/Browse/Services/{TitleList,Card,Cards,HomeContent}.php`, `modules/Browse/Language/{en,ro}/Browse.php`, `modules/Browse/Tests/Support/BrowseTestCase.php` (reset `apiPresenter`), `modules/Identity/Controllers/Api/ApiController.php`, `modules/Activity/Controllers/Api/ActivityController.php`, `modules/Identity/Filters/ViewScope.php`, `modules/Identity/Tests/ViewScopeTest.php`, `docs/openapi.yaml`, `docs/API.md`

**Interfaces:**
- Consumes: `Artwork::signed()`, `ApiTestCase`.
- Produces:
  - `ApiController::paging(): array{int, int}` (`[page, per_page]`: positive integers of up to 9 digits, defaults 1 and 50, `per_page` capped at 200) and `paged(array $data, int $page, int $perPage, int $total): ResponseInterface`; moved from `ActivityController`, which uses them.
  - `CatalogApiController extends ApiController`: `actor(): Actor`, `profile(): Profile`, `notFound(): ResponseInterface` (`404 not_found`, `Browse.error.notFound`), `id(string $id): int` (0 above 18 digits).
  - `service('apiPresenter')`: `image(?string $address, int $accountId): ?string`; `card(Card $card, int $accountId): array` → `{id, kind, name, year, poster, state, percent, position_ms, duration_ms, remaining_episodes, resolution, media_file_id, season_number, episode_number, show_id}` (`show_id` is `dismissId` for an episode, else null; `position_ms` 0 when not partly watched); `ref(Title $title, ?Title $show): array` → `{id, kind, name, year, season_number, episode_number, show: {id, name, year}|null}` with `releaseYear()`.
  - `Card` gains trailing `int $positionMs = 0, ?int $seasonNumber = null, ?int $episodeNumber = null`; `Cards::of` sets `positionMs`, `HomeContent::continueRow` sets all three and `durationMs`. No web view changes.
  - `TitleList::page(Actor, int $profileId, TitleKind, ListFilters, int $perPage = CatalogBrowser::PAGE_SIZE): TitleListing`; `TitleList::genres(Actor, TitleKind): array<int, string>`, used by `choices()` too.
- Routes (schemas `Library`, `Card`, `Genre` in the description):
  - `GET libraries` → paged `{id, name, kind, enabled}` of `libraryAccess->visible()`.
  - `GET titles?kind=movie|show` → paged `Card`. `kind` is required, otherwise `422 validation_failed` with `errors.kind` (`Browse.error.kind`). `q, state, library, year, genre, resolution, audio_lang, sub_lang, sort, reverse` are read by `ListFilters::fromQuery`, so an unusable value is ignored. Cards are not detailed, as in the web grid.
  - `GET genres?kind=` → `{data: [{id, name}], meta}`; `GET years?kind=` → `{data: [int], meta}`, newest first; one page holding everything, `meta` as `GET devices` answers; same `kind` rule.

- [ ] **Step 1: Write the failing tests** (`TitleListApiTest extends ApiTestCase`; send with `$this->bearer($this->device($this->ana), 'GET', …)`)
  - `testListGivesTheTitlesOfTheWebListInItsOrder`: for `sort=year`, `sort=added&reverse=1`, `genre=`, `year=`, `state=unwatched`, `q=` with a typo, `audio_lang=`: the names equal `names(results('movies?…'))` of the web page for the same parameters.
  - `testPagesAndMeta`: 3 movies, `per_page=2` → 2 then 1, `meta.total = 3`; `page=3` → `data = []`, `meta = {page: 3, per_page: 2, total: 3}`; `per_page=999` → `meta.per_page = 200`.
  - `testHiddenLibrariesNeverShow`: bob's movie, genre, year and library are absent from `titles`, `genres`, `years`, `libraries`; `titles?library={bobs}` is empty.
  - `testKindIsRequired` (`''`, `season`, `kind[]=movie` → `422`); `testOddParametersAreIgnored` (`q[]=a`, `page=-1`, `year=abc`, `sort=x` → `200`).
  - `testPosterIsASignedAddress`: with `picture()`, `poster` starts `/artwork/pmsa_` and fetching it answers `200`; with `encryption.key = ''`, `poster` is null and the list is `200`.
  - `testRefusals`: no token and no session → `401 unauthenticated`; a device without a selected profile → `403 profile_required`; a session request also works (`api()`).
  - `testResponsesMatchTheDescription`: `assertDocumented` for a card and a library.
- [ ] **Step 2:** Run; expected FAIL (404 routes).
- [ ] **Step 3: Implement.** A requested page above `TitleListing::$pages` gives empty `data` and keeps the requested number in `meta`. Add the four paths to `ViewScope::ALLOWED['GET']` and `ViewScopeTest::ALLOWED`. Move the built rows of the API.md Catalog table out of "not built", with the parameters above (`reverse`, not `order`).
- [ ] **Step 4:** Run `modules/Browse`, `modules/Activity`, `modules/Identity/Tests/ViewScopeTest.php`, `tests/feature/OpenApiTest.php`; expected PASS.
- [ ] **Step 5: Check on the running stack:** with a device token for a local test account, `GET http://localhost:<PMS_HTTP_PORT>/api/v1/titles?kind=movie`, then `curl -si` one `poster`: `200`, exactly one `Access-Control-Allow-Origin: *`, and `docker compose logs nginx` shows `/artwork/[redacted]`.
- [ ] **Step 6: Commit** `feat: list titles and libraries through the API`

### Task 4: Title details and children

**Files:**
- Create: `modules/Browse/Services/TitleDocuments.php`, `modules/Browse/Tests/TitleDetailApiTest.php`
- Modify: `modules/Browse/Services/TitlePages.php`, `modules/Activity/Services/ViewingService.php`, `modules/Browse/Controllers/Api/TitleController.php`, `modules/Browse/Config/{Routes,Services}.php`, `modules/Browse/Tests/Support/BrowseTestCase.php` (reset `titleDocuments`, `mediaDetails`), `ViewScope.php`, `ViewScopeTest.php`, `docs/openapi.yaml`, `docs/API.md`

**Interfaces:**
- Consumes: `CatalogApiController`, `ApiPresenter`, `service('titlePages')`, `service('viewing')`, `service('profileLists')->has()`, `service('mediaDetails')->streams()/subtitles()`.
- Produces:
  - `TitlePages::overview(Actor, int $profileId, Title $show): ?array` (the `common()` data plus `enabled`, `numbers`, `state`, `next`; null when no episode has a file) and `TitlePages::episodes(Actor, int $profileId, Title $show, int $season): ?array{seasonId: int, enabled: bool, episodes: list<array{episode: Title, files: list<TitleFile>}>, progress: array<int, Progress>, play: array<int, int>, stills: array<int, string>}` (ascending; null for a season without files). `show()` is rebuilt on these two and returns exactly what it did.
  - `ViewingService::seasonStates(Actor, int $profileId, int $showId): array<int, array{state: string, episodes: int, watched: int, partial: int}>` by season number, loading the show once.
  - `service('titleDocuments')`: `details(Actor, int $profileId, int $titleId): ?array`, `children(Actor, int $profileId, int $titleId): ?list<array>`; null → `404`.
- `GET titles/{id}` (visibility: `catalog->find()` and `top()`), by kind:
  - movie: `{id, kind, name, original_name, year, release_date, overview, rating, content_rating, duration_ms, resolution, poster, backdrop, genres: [{id, name}], cast: [{name, character}], directors: [string], collection: {id, name}|null, enabled, state: {state, position_ms, duration_ms, media_file_id, play_count, last_played_at}, favorite, watchlist, files: [File]}`; `404` without a file, as on the web.
  - show: the same fields without `duration_ms, resolution, collection, files`; `state: {state, episodes, watched, partial}`; plus `up_next: {title: TitleRef, media_file_id, position_ms, kind}|null` (`kind`: `resume|next|start|again`).
  - season: `{id, kind, season_number, show: {id, name, year}, enabled, state}`; episode: `{id, kind, name, season_number, episode_number, show, overview, release_date, duration_ms, still, enabled, state, files}`. `404` for a season or episode without a file.
  - `File`: `{id, name, status, duration_ms, part, version, video: {codec, width, height, hdr_format}|null, audio: [{index, codec, channels, language, label, default}], subtitles: [{id, language, forced, sdh, format}]}`; `index` and subtitle `id` are what `POST playback` takes as `audio_stream_index` and `subtitle_id`.
- `GET titles/{id}/children` → paged. Show: seasons with files in the service's order (specials last), `{id, kind: "season", season_number, state, episodes, watched, partial}`. Season: `{id, kind: "episode", name, season_number, episode_number, overview, duration_ms, still, state, position_ms, media_file_id}`, ascending; `media_file_id` null when nothing can be played. Movie or episode: empty.

- [ ] **Step 1: Write the failing tests** (`TitleDetailApiTest extends ApiTestCase`)
  - `testMovieDetails`: genres, cast, collection, both state flags after `PUT …/favorite`, and one file with its audio and subtitle tracks; `media_file_id` equals the one in `GET …/state`.
  - `testShowSeasonEpisode`: `up_next.kind = start`, after watching `1x1` to the end `next` with the id of `1x2`; children of the show list seasons `[1, 2, 0]`; children of season 1 list episodes `[1, 2]` with `state` and `position_ms` of the profile; a season without files is absent.
  - `testADisabledLibraryOffersNothingToPlay`: `enabled = false`, `state.media_file_id`, `up_next` and every child `media_file_id` null.
  - `testHiddenAndUnknownTitlesAre404`: each of bob's movie, show, season and episode on both routes; ids `999999` and 30 nines; a movie without files.
  - `testNoPathsAreExposed`: the JSON holds neither the media root nor the folder `ana/films`.
  - `testResponsesMatchTheDescription`: the four kinds, `File`, both child shapes.
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement** as above; images only through `ApiPresenter::image()`. Add both routes to the description (`oneOf` for the four kinds), `ViewScope` and its test.
- [ ] **Step 4:** Run `modules/Browse` (the web title pages prove `show()` unchanged), `modules/Activity`, `ViewScopeTest`, `OpenApiTest`; expected PASS.
- [ ] **Step 5: Commit** `feat: title details through the API`

### Task 5: Home, search, collections and *Continue* removal

**Files:**
- Create: `modules/Browse/Controllers/Api/{HomeController,SearchController,CollectionController}.php`, `modules/Browse/Tests/HomeSearchCollectionApiTest.php`
- Modify: `modules/Browse/Services/ApiPresenter.php`, `modules/Browse/Config/Routes.php`, `modules/Activity/Config/Routes.php`, `modules/Activity/Controllers/Api/ActivityController.php`, `ViewScope.php`, `ViewScopeTest.php`, `modules/Browse/Tests/ContinueRemovalTest.php`, `docs/openapi.yaml`, `docs/{API,ARCHITECTURE,SECURITY}.md`, `TASKS.md`, `CHANGELOG.md`

**Interfaces:**
- Consumes: `service('homeContent')`, `service('searchResults')`, `service('catalogCollections')`, `service('collectionCards')`, `service('collectionPages')`, `service('watchProgress')->removeFromContinue()`, Task 3's presenter and base controller.
- Produces: `ApiPresenter::collection(CollectionCard $card, int $accountId): array` → `{id, name, poster, state, movies: int, watched: int}`.
- Routes:
  - `GET home` → `{featured: {title: Card, media_file_id, backdrop, overview}|null, continue: [Card], recent: [Card]}`.
  - `GET search?q=` → `{collections: [Collection], movies: [Card], shows: [Card], episodes: [TitleRef], people: [{name, titles: [TitleRef]}]}`; `q` as `ListFilters` reads it; under `SearchResults::MIN_TEXT` characters every list is empty with `200`.
  - `GET collections?q=&page=&per_page=` → paged `Collection`; a page past the end is empty.
  - `GET collections/{id}` → `{id, name, overview, poster, backdrop, state, movies, watched, next: Card|null, items: [Card]}` (release order, detailed cards); `404` when the account sees none of its movies.
  - `DELETE titles/{id}/continue` → `204`; unknown or hidden → `404 not_found`.

- [ ] **Step 1: Write the failing tests**
  - `testHomeMatchesTheWebHome`: same titles in `continue` and `recent` as the page; a continue episode has `show_id`, `season_number`, `episode_number`, `position_ms > 0`; `featured.title.id` is the first of `continue`; an account with nothing gets `{featured: null, continue: [], recent: []}`.
  - `testSearchGroupsAndShortText` (a movie, an episode, a person, a collection by one text; `q=a` and `q[]=x` → all empty).
  - `testCollectionsAndOne`: `movies`/`watched` counts, `next.id` is the first unwatched, `items` in release order.
  - `testHiddenLibrariesNeverShow`: bob's titles, people and collection are absent from `home`, `search`, `collections`; `collections/{bobs}` → `404`; a collection of both libraries counts only ana's movies.
  - `testResponsesMatchTheDescription`.
  - `ContinueRemovalTest`: `testTheApiRemovesATitle` (`204`, gone from `continue-watching`, for a `webos` token); `testTheApiRefusesAHiddenTitle` (`404`); `testACookieRequestStillNeedsCsrf` (`403 csrf_invalid`, entry kept).
- [ ] **Step 2:** Run; expected FAIL.
- [ ] **Step 3: Implement** as above; add the routes to the description, `ViewScope` (`DELETE titles/{id}/continue` too) and its test.
- [ ] **Step 4:** Run `modules/Browse`, `modules/Activity`, `ViewScopeTest`, `OpenApiTest`; expected PASS.
- [ ] **Step 5: Documents.** API: catalog section lists every endpoint with its shape or points to `openapi.yaml`; the "Catalog, artwork … do not exist yet" sentence keeps only administration; collections have JSON endpoints now. SECURITY: `view` devices browse. ARCHITECTURE: ADR-20 and §8 "not built yet" sentence now names administration only. TASKS: check T13.2 with what was and was not tried (no real app or television). CHANGELOG: one entry, naming the signed pictures, the `encryption.key` need and the Nginx configuration change.
- [ ] **Step 6:** Run the whole suite in the background, plus `composer cs` and `composer analyse`; expected PASS.
- [ ] **Step 7: Commit** `feat: home, search and collections through the API`
