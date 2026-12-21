# Likes, dislikes and discovery Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Per-account likes and dislikes on movies, shows and people, and a list of suggested titles that are not on the server, with hide, "seen" and "want it" marks and a wanted list.

**Architecture:** `Activity` stores marks keyed by TMDB ids. `Metadata` keeps the records TMDB already sends about titles the server does not have, and fetches a few more. A new module `Discovery` holds the scoring rules (pure, unit-tested), the `build_suggestions` job, the stored lists and the pages; `Browse` shows the Home row and the buttons on title and person pages.

**Tech Stack:** PHP 8.4, CodeIgniter 4 modules, SQLite (migrations as raw SQL like the existing ones), PHPUnit, vanilla ES modules, Bootstrap 5.

**Spec:** `docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md` (approved 2026-12-21). Read it before any task; section numbers below (§n) refer to it.

## Global Constraints

- `declare(strict_types=1)`, PSR-12, typed properties and returns; thin controllers, rules in services, SQL in repositories.
- PHP-FPM never calls TMDB; pages only read stored data and queue jobs.
- Schema changes only through migrations, one file per module, named `YYYY-MM-DD-HHMMSS_Name.php` dated 2026-12-21 or later.
- All visible text through `lang()`, in `en` and `ro`. `tests/feature/UiStringsTest.php` must pass.
- No CDN, no build step, no new Composer dependency.
- Module dependencies only as ARCHITECTURE §3 says; `Discovery` may depend on Identity, Library, Catalog, Metadata, Activity, Jobs; `Browse` and `Admin` gain Discovery.
- Every number of §8 and §9 is a property of `Modules\Discovery\Config\Discovery`, with the spec's value as default.
- Commit only the files of the task, by path (`git add -- <paths>`, `git commit -- <paths>`); other sessions have uncommitted work in this checkout. Never `git commit -a`.
- Before pushing, test an export of `HEAD` on a clean tree, not the working tree.
- Run tests in the container: `docker compose exec php vendor/bin/phpunit <path>`.

## Review Focus

1. **A title in a library the account may not see.** It must count as absent: suggestable, no signal from it, its cover not served to that account. Test in Task 7.
2. **Marking an id the account was never shown.** A POST with an arbitrary `tmdb_id` must be refused (§6). Test in Task 9.
3. **TMDB data expires or the library is deleted.** Marks and the wanted list stay; a suggestion whose record is gone is hidden, not an error. Tests in Tasks 1 and 7.
4. **No TMDB token, or an account with no history.** The job does nothing / the cold start applies; pages say so instead of failing. Tests in Tasks 6 and 8.
5. **Two quick marks in a row and a running build.** The 60-second delay and `dedupeKey` give one build; a mark made after the build started is still applied when the page is read. Tests in Tasks 8 and 9.

---

### Task 1: Marks in Activity

**Files:**
- Create: `modules/Activity/Database/Migrations/2026-12-21-100000_CreateTasteMarks.php`
- Create: `modules/Activity/Repositories/MarkRepository.php`
- Create: `modules/Activity/Services/TitleMark.php` (enum), `modules/Activity/Services/TasteMarks.php`, `modules/Activity/Events/TasteChanged.php`
- Modify: `modules/Activity/Config/Services.php`, `modules/Activity/Services/ProgressService.php`
- Test: `modules/Activity/Tests/TasteMarksTest.php`

**Interfaces:**
- Produces:
  - `enum TitleMark: string { Like = 'like'; Dislike = 'dislike'; Hidden = 'hidden'; }`
  - `final readonly class TasteChanged { const EVENT = 'activity_taste_changed'; public function __construct(public int $profileId) }`
  - `TasteMarks::markTitle(int $profileId, string $kind, int $tmdbId, ?TitleMark $mark): void` (null clears; `$kind` is `movie`|`show`, anything else throws `InvalidArgumentException`)
  - `TasteMarks::markPerson(int $profileId, int $tmdbId, ?TitleMark $mark): void` (only Like, Dislike, null)
  - `TasteMarks::want(int $profileId, string $kind, int $tmdbId): void`, `unwant(...)`: same arguments
  - `TasteMarks::titleMarks(int $profileId): array<string, array{mark: TitleMark, updatedAt: string}>` keyed `"movie:603"`
  - `TasteMarks::personMarks(int $profileId): array<int, array{mark: TitleMark, updatedAt: string}>` by TMDB id
  - `TasteMarks::wanted(int $profileId): list<array{kind: string, tmdbId: int, createdAt: string}>` newest first
  - `TasteMarks::wantedByAll(): list<array{kind: string, tmdbId: int, profiles: int}>` most wanted first
  - `TasteMarks::titleMark(int $profileId, string $kind, int $tmdbId): ?TitleMark`, `personMark(int $profileId, int $tmdbId): ?TitleMark`
  - service `tasteMarks`

- [ ] **Step 1: Write the failing tests** in `TasteMarksTest extends ActivityTestCase`:
  - `testAMarkReplacesTheEarlierOne`: like then dislike `movie:603` → `titleMark` is `Dislike`, one row.
  - `testNullClearsAMark`.
  - `testMarksAreOfOneProfileOnly`: Ana's like is not in Bob's `titleMarks`.
  - `testMarksSurviveTheTitleAndItsMetadata`: like the TMDB id of a matched movie, delete its library, `titleMarks` still has it.
  - `testAPersonCannotBeHidden`: `markPerson(..., TitleMark::Hidden)` throws `InvalidArgumentException`.
  - `testEveryChangeAnnouncesTasteChanged`: listen to `TasteChanged::EVENT`; mark, clear, want, unwant → four events with the profile id.
  - `testATitleBecomingWatchedAnnouncesTasteChanged`: play a movie past 90 % → one event; a report that leaves it partial → none.
  - `testWantedByAllCountsProfiles`.

- [ ] **Step 2: Run** `docker compose exec php vendor/bin/phpunit modules/Activity/Tests/TasteMarksTest.php`. Expected: FAIL, class not found.

- [ ] **Step 3: Migration.** Three tables as §6 gives them, in the style of `CreateCustomLists`:
  - `title_marks (profile_id INTEGER NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, kind TEXT NOT NULL CHECK (kind IN ('movie','show')), tmdb_id INTEGER NOT NULL CHECK (tmdb_id > 0), mark TEXT NOT NULL CHECK (mark IN ('like','dislike','hidden')), created_at TEXT NOT NULL, updated_at TEXT NOT NULL, PRIMARY KEY (profile_id, kind, tmdb_id))`
  - `person_marks (profile_id …, tmdb_id …, mark TEXT NOT NULL CHECK (mark IN ('like','dislike')), created_at, updated_at, PRIMARY KEY (profile_id, tmdb_id))`
  - `wanted_titles (profile_id …, kind …, tmdb_id …, created_at TEXT NOT NULL, PRIMARY KEY (profile_id, kind, tmdb_id))` and an index on (`kind`, `tmdb_id`).

- [ ] **Step 4: Implement** `MarkRepository extends Repository` (upsert with `ON CONFLICT … DO UPDATE SET mark = excluded.mark, updated_at = excluded.updated_at`, keeping `created_at`), `TasteMarks` (validates, writes, then `Events::trigger(TasteChanged::EVENT, new TasteChanged($profileId))`), the service in `Config/Services.php`. In `ProgressService::report()` and `markWatched()`, after the write, trigger the same event when any title's state went from not watched to watched.

- [ ] **Step 5: Run** the test file. Expected: PASS. Then the Fast suite: `docker compose exec php vendor/bin/phpunit --testsuite Fast`. Expected: PASS.

- [ ] **Step 6: Commit** the files above: `Activity: likes, dislikes, hidden and wanted titles by TMDB id`.

---

### Task 2: Like and dislike on title and person pages

**Files:**
- Create: `modules/Browse/Controllers/TasteController.php`, `modules/Browse/Views/taste-buttons.php`
- Modify: `modules/Browse/Config/Routes.php`, `modules/Browse/Services/TitlePages.php`, `modules/Browse/Services/PersonPages.php`, `modules/Browse/Views/movie.php`, `modules/Browse/Views/show.php`, `modules/Browse/Views/person.php`, `modules/Browse/Language/{en,ro}/Browse.php`
- Test: `modules/Browse/Tests/TasteButtonsTest.php`

**Interfaces:**
- Consumes: `tasteMarks` (Task 1); `Title::$tmdbId`, `Title::$metadataState`; `TitleFacts::person()` returns `tmdbId`.
- Produces: routes `POST titles/(:num)/taste` and `POST people/(:num)/taste`, field `value` = `like` | `dislike` | `none`. Page data key `taste` = `?TitleMark` on movie, show and person pages (null also when the buttons are not offered; `tasteOffered` bool says which).

- [ ] **Step 1: Write the failing tests** (`TasteButtonsTest extends BrowseTestCase`):
  - `testAMatchedMovieOffersLikeAndDislike`: page of a matched movie with `tmdb_id` 603 contains both buttons; submit `value=like` → redirect to `/titles/{id}#actions`, `tasteMarks->titleMark(profile, 'movie', 603)` is `Like`, the page shows the like button pressed (`aria-pressed="true"`).
  - `testPressingTheActiveButtonClearsIt`: `value=none` → mark null.
  - `testAnUnmatchedTitleHasNoButtons`: no `tmdb_id` → no buttons; submit → 404.
  - `testATitleTheAccountCannotSeeIs404`: Bob's library title, submitted by Ana → 404 (`assertSubmitNotFound`).
  - `testAPersonCanBeLiked`: person page has buttons; submit → `personMark` is `Like`; a person none of whose titles Ana may see → 404.
  - `testAnUnknownValueIs404`.

- [ ] **Step 2: Run** `docker compose exec php vendor/bin/phpunit modules/Browse/Tests/TasteButtonsTest.php`. Expected: FAIL.

- [ ] **Step 3: Implement.** `TasteController::title(string $id): RedirectResponse` finds the title with `service('catalog')->find($actor, …)`, refuses unless it is a movie or show, `metadataState` is Matched and `tmdbId` is set; `person(string $id)` uses `service('personPages')->of(...)` for the access check and its `tmdbId`. Buttons are forms (CSRF), toggles with `aria-pressed`, labels `Browse.taste.like` / `Browse.taste.dislike` / `Browse.taste.likedHint`. Place them on movie and show pages beside the existing actions (`#actions`), on the person page under the name.

- [ ] **Step 4: Run** the test file and `modules/Browse/Tests/TitlePagesTest.php`, `modules/Browse/Tests/TmdbOnPagesTest.php`. Expected: PASS.

- [ ] **Step 5: Commit**: `Like and dislike on movie, show and person pages`.

---

### Task 3: Check TMDB's answers and keep the candidate rows it sends

**Files:**
- Create: `modules/Metadata/Database/Migrations/2026-12-21-110000_CreateTmdbCandidates.php`, `modules/Metadata/Data/CandidateRecord.php`
- Modify: `modules/Metadata/Data/TitleExtras.php`, `modules/Metadata/Data/FilmographyEntry.php`, `modules/Metadata/Data/PersonDetails.php` (if the candidates travel there), `modules/Metadata/Services/Tmdb/TmdbMapper.php`, `modules/Metadata/Repositories/MetadataRepository.php`, `modules/Metadata/Tests/Support/Fixtures.php`
- Test: `modules/Metadata/Tests/CandidateRecordsTest.php`

**Interfaces:**
- Produces:
  - `final readonly class CandidateRecord { __construct(public TitleKind $kind, public int $tmdbId, public string $name, public ?string $releaseDate, public ?string $posterPath, public ?string $overview, public array $genreIds /* list<int> */, public ?float $rating, public ?int $votes, public ?string $originalLanguage, public bool $adult) }`
  - `TitleExtras::$candidates`: `list<CandidateRecord>`, the recommendation rows in TMDB's order (the existing `$recommendations` ids stay).
  - `FilmographyEntry` gains `public ?int $order` (movie cast only), `public ?CandidateRecord $record`; `toArray()` gains `order`.
  - `MetadataRepository::saveCandidates(list<CandidateRecord> $records, DateTimeInterface $fetchedAt): void` (upsert by `kind`, `tmdb_id`; never overwrites `imdb_id`).
  - Table `tmdb_candidates` as §7 gives it, plus `attempted_at` null (the last full lookup tried, Task 5) and `full_fetched_at` null (the last full lookup that worked); `candidate_recommendations` as §7, primary key (`kind`, `source_tmdb_id`, `tmdb_id`).

- [ ] **Step 1: Look at real answers.** With the development token set, run in the container a throwaway script (scratchpad, not committed) that builds `TmdbClient` as `Modules\Metadata\Config\Services::metadataProvider()` does and prints, for `movie/603?append_to_response=recommendations`, the keys of `recommendations.results[0]`; for `person/287?append_to_response=combined_credits`, the keys of one movie cast row, one TV cast row and one crew row. Expected: movie recommendation rows carry `genre_ids`, `vote_average`, `vote_count`; TV cast rows carry `episode_count` and no `order`. Write what was seen into the spec's §5 in place of each **(validate)**, and shape `Fixtures.php`'s `recommendations` and `combined_credits` rows like the real ones (with made-up values).
  If a movie recommendation row lacks `genre_ids` or `vote_count`, stop and report: §5's fallback (one `movie/{id}` request per candidate) changes Task 5.

- [ ] **Step 2: Write the failing tests** (`CandidateRecordsTest`, database test like the existing Metadata sync tests with `FakeTmdb`):
  - `testALookupKeepsTheRecommendedRecords`: looking up a movie whose fixture recommends 604 and 605 → two `tmdb_candidates` rows with name, year, genres, rating, votes; `title_recommendations` unchanged.
  - `testAPersonLookupKeepsTheirTitles`: `fetch_person` → a row per filmography title; the movie entry's `order` is stored in `people.filmography`, the show entry's `order` is null and `episodes` set.
  - `testAnAdultRowIsNotKept`.
  - `testAFullRecordKeepsItsImdbIdWhenARowArrivesLater`: set `imdb_id`, save the same candidate from a recommendation row → `imdb_id` stays.

- [ ] **Step 3: Run** `docker compose exec php vendor/bin/phpunit modules/Metadata/Tests/CandidateRecordsTest.php`. Expected: FAIL.

- [ ] **Step 4: Implement.** Migration; mapper reads the rows (`extras()` for recommendations, `filmographyEntry()` for credits, using the existing `rows()`, `int()`, `date()`, `imagePath()`, `rating()` helpers); `saveExtras()` and `savePerson()` call `saveCandidates()` inside their transaction.

- [ ] **Step 5: Run** the new test and `modules/Metadata/Tests` whole. Expected: PASS.

- [ ] **Step 6: Commit** (spec, fixtures, code): `Metadata: keep the records TMDB sends about titles the server does not have`.

---

### Task 4: Fill what is already matched

**Files:**
- Create: `modules/Catalog/Database/Migrations/2026-12-21-120000_AddRecommendationsChecked.php`, `modules/Metadata/Database/Migrations/2026-12-21-120100_AddFilmographyVersion.php`
- Modify: `modules/Catalog/Repositories/TitleMetadataRepository.php`, `modules/Metadata/Repositories/MetadataRepository.php`, `modules/Metadata/Data/PersonDetails.php` or `MetadataRepository::savePerson`
- Test: `modules/Metadata/Tests/CandidateBackfillTest.php`

**Interfaces:**
- Produces: `titles.recommendations_checked` (boolean, default false; set true by `TitleMetadataRepository::apply()` for movies and shows); `people.filmography_version` (integer default 0; `MetadataRepository::FILMOGRAPHY_VERSION = 2` written by `savePerson()`).

- [ ] **Step 1: Write the failing tests:**
  - `testAMatchedTitleFromBeforeIsLookedUpOnce`: matched movie with `recommendations_checked = false` and fresh `metadata_fetched_at` is in `CatalogMetadata::pending()`; after the lookup it is not, and `tmdb_candidates` has its recommendations.
  - `testAPersonWithAnOldFilmographyIsFetchedAgain`: `details_fetched_at` yesterday, `filmography_version = 0` → `personToFetch()` returns them; after `savePerson()` it returns null.
  - `testAFailedTryWaitsLikeOthers`: the 24-hour retry of `pending()` and the 6-hour wait of `personToFetch()` still apply.

- [ ] **Step 2: Run** the test. Expected: FAIL.

- [ ] **Step 3: Implement** the two migrations, a clause in `pending()` beside the `collection_checked` one (same retry rule), the `filmography_version` condition in `personToFetch()`, and the writes.

- [ ] **Step 4: Run** the test and `modules/Metadata/Tests`, `modules/Catalog/Tests`. Expected: PASS.

- [ ] **Step 5: Commit**: `Look up matched titles and people once more for their candidate records`.

---

### Task 5: `fetch_candidate` and expiry of candidate records

**Files:**
- Create: `modules/Metadata/Jobs/FetchCandidateJob.php`, `modules/Metadata/Services/Sync/CandidateLookup.php`, `modules/Metadata/Services/CandidateFacts.php`
- Modify: `modules/Metadata/Config/Registrar.php`, `modules/Metadata/Config/Services.php`, `modules/Metadata/Services/Sync/MetadataRetention.php`, `modules/Metadata/Repositories/MetadataRepository.php`, `modules/Metadata/Data/MovieDetails.php` and `ShowDetails.php` (votes)
- Test: `modules/Metadata/Tests/CandidateLookupTest.php`

**Interfaces:**
- Consumes: `CandidateRecord`, `saveCandidates()` (Task 3).
- Produces:
  - job type `fetch_candidate`, payload `{kind: 'movie'|'show', tmdb_id: int}`; `CandidateLookup::request(string $kind, int $tmdbId): bool` (queues with `dedupeKey` `fetch_candidate:{kind}:{id}`, false when fresh or tried in the last 6 hours or no token); `CandidateLookup::fetch(string $kind, int $tmdbId): void` (one `movie/{id}` or `tv/{id}` request through `MetadataProvider::movie()`/`show()`; writes the full record with `imdb_id` and replaces its `candidate_recommendations`).
  - `CandidateFacts` (service `candidateFacts`), read-only, for Discovery:
    - `records(list<array{string, int}> $keys): array<string, CandidateRecord>` keyed `"movie:603"`, only rows younger than `expireAfterDays`
    - `recommendationsOf(string $kind, int $tmdbId): list<int>` from `candidate_recommendations`
    - `isFresh(string $kind, int $tmdbId): bool` (full record fetched within `refreshAfterDays`)
    - `recordsWithGenre(): array<int, int>` count of candidates per TMDB genre id (for `n_g`)
    - `genreNames(list<int> $tmdbGenreIds): array<int, string>`
  - `MovieDetails`/`ShowDetails` gain `?int $votes`.

- [ ] **Step 1: Write the failing tests:**
  - `testFetchKeepsTheFullRecordAndItsRecommendations`.
  - `testRequestDoesNotQueueAFreshRecord` and `testRequestDoesNothingWithoutAToken`.
  - `testAnExpiredCandidateGoesWithItsRecommendations`: `fetched_at` 176 days ago → `MetadataRetention::purge()` deletes the row and its `candidate_recommendations` rows; `CandidateFacts::records()` no longer returns it.
  - `testAMissingRecordAtTmdbIsNotRetriedAtOnce`: provider throws `NotFoundException` → no row, `request()` false for 6 hours.

- [ ] **Step 2: Run** the test. Expected: FAIL.

- [ ] **Step 3: Implement**, following `PersonLookup` and `FetchPersonJob` (same handling of `RateLimitedException`, `ProviderUnavailableException`, `AuthenticationException`). Failed tries set `attempted_at`; a full lookup sets `full_fetched_at`, which `isFresh()` reads. Expiry goes in `MetadataRetention::purge()`, by `fetched_at`.

- [ ] **Step 4: Run** the test and `modules/Metadata/Tests`. Expected: PASS.

- [ ] **Step 5: Commit**: `Metadata: fetch_candidate and expiry of candidate records`.

---

### Task 6: The scoring rules

**Files:**
- Create: `modules/Discovery/Config/Discovery.php`, `modules/Discovery/Services/Rules/{Signal,PersonCredit,CandidateInput,Taste,TasteBuilder,Scorer,Suggestion,Reason,ReasonKind}.php`
- Test: `modules/Discovery/Tests/Rules/ScorerTest.php`, `modules/Discovery/Tests/Rules/TasteBuilderTest.php`

**Interfaces:**
- Produces (no database, no framework services):
  - `final readonly class Signal { __construct(public string $kind, public int $tmdbId, public float $weight, public array $genreIds /* list<int> */, public array $credits /* list<PersonCredit> */, public array $recommends /* list<int> TMDB ids, TMDB's order */) }`
  - `final readonly class PersonCredit { __construct(public int $tmdbId, public string $role /* actor|director|writer */, public ?int $order, public ?int $episodes) }`
  - `final readonly class CandidateInput { __construct(public string $kind, public int $tmdbId, public array $genreIds, public array $credits /* list<PersonCredit> of top people only */, public ?float $rating, public ?int $votes, public ?int $collectionTmdbId) }`
  - `TasteBuilder::signalWeight(string $what, int $days, int $playCount = 1, int $watchedEpisodes = 0): float` with `$what` one of `like`, `dislike`, `movie`, `show`
  - `TasteBuilder::build(list<Signal> $signals, array<int, string> $personMarks /* TMDB id => 'like'|'dislike' */, int $pool, array<int, int> $genreCounts /* TMDB genre id => n_g */): Taste`
  - `Taste { public array $people /* tmdbId => A(p) */; public array $genres /* tmdbGenreId => G(g) */; public function topPeople(): list<int> }`
  - `Scorer::score(Taste $taste, list<Signal> $signals, list<CandidateInput> $candidates, array<int, true> $begunCollections /* TMDB collection ids with a positive signal */): list<Suggestion>`, sorted by score, highest first
  - `Suggestion { string $kind; int $tmdbId; float $score; array $parts /* S, P, G, Q, bonus */; ReasonKind $first; array $reasons /* signals: list<"kind:id">, people: list<int>, genres: list<int>, collection: ?int */ }`
  - `enum ReasonKind: string { Collection = 'collection'; Similar = 'similar'; People = 'people'; Genres = 'genres'; Rated = 'rated'; }`
- `Discovery` config properties and defaults (§8, §9): `like = 3.0`, `dislike = -3.0`, `watchedOnce = 1.0`, `watchedAgain = 1.5`, `showEpisodesFull = 5`, `halfLifeDays = 365`, `coldStartSignals = 3`, `coldStartWeight = 0.2`, `billing = [[3, 1.0], [10, 0.6], [30, 0.3]]`, `episodes = [[10, 1.0], [3, 0.6], [0, 0.3]]`, `director = 1.0`, `writer = 0.5`, `personMark = 3.0`, `topPeople = 40`, `weights = ['S' => 0.35, 'P' => 0.30, 'G' => 0.20, 'Q' => 0.15]`, `collectionBonus = 0.10`, `recommendationLength = 20`, `minVotes = 50`, `voteWeight = 300`, `qualityFloor = 5.0`, `qualitySpan = 4.0`, `normalizePercentile = 95`, `firstReasonShare = 0.2`, `perKind = 200`, `dailyRequests = 200`, `rebuildDelaySeconds = 60`, `continueDelaySeconds = 600`, `activeDays = 30`.

The formulas are §8's; the order of the first reason is §8's last paragraph. Two choices the spec leaves: `G` is the cosine between the vector of `G(g)` and the candidate's genre set (each genre `1 × ln(1 + N / n_g)`), 0 when either is empty; a disliked source in `S` subtracts `|w| × (1 − position / 20)`.

- [ ] **Step 1: Write the failing tests** (plain `PHPUnit\Framework\TestCase`, values from the config defaults):
  - `testTheOwnersExample`: signals A, B, C (watched once, today) each crediting actors 1 and 2 at order 0; candidates D and E crediting actor 1 or 2 at order 0, F crediting nobody, all with the same genres and rating → D and E score above F and their first reason is `People` with person 1 or 2 in `reasons.people`.
  - `testADislikeLowersWhatItRecommends`: candidate X in the recommendations of a liked and a disliked signal scores below Y recommended only by the liked one.
  - `testWeightHalvesInAYear`: `signalWeight('movie', 365)` is `0.5`; `signalWeight('movie', 0, playCount: 2)` is `1.5`; `signalWeight('show', 0, watchedEpisodes: 2)` is `0.4`.
  - `testABillingPositionAndEpisodesCountAsTheSpecSays`: order 2 → 1.0, 7 → 0.6, 25 → 0.3; show credit with 12 episodes → 1.0, 5 → 0.6, 1 → 0.3.
  - `testFewVotesDoNotCarryARating`: rating 9.5 with 4 votes has a lower `Q` than 8.0 with 20 000 votes.
  - `testACollectionPartLeadsWithItsCollection`: bonus 0.10 and `first` is `Collection`.
  - `testWithNothingElseTheFirstReasonIsRated`.
  - `testTopPeopleAreTheFortyHighest`: 50 people with positive affinity → `topPeople()` has 40, highest first; a person with a dislike mark and no titles has negative affinity and is not in it.
  - `testScoresStayBetweenZeroAndOne`.

- [ ] **Step 2: Run** `docker compose exec php vendor/bin/phpunit modules/Discovery/Tests/Rules`. Expected: FAIL.

- [ ] **Step 3: Implement** the classes. The module directory is picked up by `app/Config/Autoload.php` (every folder under `modules/`).

- [ ] **Step 4: Run** the tests. Expected: PASS.

- [ ] **Step 5: Commit**: `Discovery: the rules that score suggestions`.

---

### Task 7: The `Discovery` module and its stored lists

**Files:**
- Create: `modules/Discovery/Database/Migrations/2026-12-21-130000_CreateSuggestions.php`, `modules/Discovery/Repositories/SuggestionRepository.php`, `modules/Discovery/Services/SuggestionBuilder.php`, `modules/Discovery/Services/Suggestions.php`, `modules/Discovery/Config/Services.php`
- Modify: `docs/ARCHITECTURE.md` (§3 table), `tests/feature/ModuleDependenciesTest.php` (`ALLOWED`: add `'Discovery' => ['Identity', 'Library', 'Catalog', 'Metadata', 'Activity', 'Jobs']`, add `Discovery` to `Browse` and `Admin`), `app/Autoload/ModuleFileLocator.php` (`Services`, later `Routes`, `Registrar`, `Events`), `modules/Activity/Services/StateOverview.php` only if a method is missing (below)
- Test: `modules/Discovery/Tests/SuggestionBuilderTest.php`

**Interfaces:**
- Consumes: Task 6 rules; `tasteMarks`; `stateOverview->played()` (`TitleState` has state, watched episodes, `lastPlayedAt`); play counts through an `Activity` service (add `StateOverview::playCounts(int $profileId): array<int, int>` if none exists); `catalog->visibleIds()`, `CatalogMetadata::ofRecords()`; `titleFacts` (genres, credits, `recommendedOf`), `candidateFacts` (Task 5); the parts of a collection no visible library holds (add `CatalogCollections::missingParts(Actor $actor, list<int> $movieIds): array<int, list<int>>` keyed by the collection's TMDB id, if no such method exists).
- People of a liked or disliked title that is not on the server: a person counts for it when their stored `people.filmography` names that TMDB id (§8, Taste).
- Produces:
  - table `suggestions` (§9) plus `discovery_budget (profile_id PK, day TEXT, used INTEGER)`
  - `SuggestionBuilder::build(Actor $actor, int $profileId): BuildResult` where `final readonly class BuildResult { __construct(public int $stored, public list<array{string, string, int}> $wantedLookups /* ['person'|'candidate', kind, tmdbId] */) }`: scores with what is stored, replaces the profile's rows in one transaction, returns the lookups still missing (the caller decides what the budget allows)
  - `Suggestions::page(Actor $actor, int $profileId, ?string $kind, int $page): array{items: list<array{kind: string, tmdbId: int, record: CandidateRecord, score: float, parts: array, first: ReasonKind, reasons: array}>, total: int}` (filters at read time: marks, wanted, now on the server for this account, missing record)
  - `Suggestions::row(Actor $actor, int $profileId): list<…same item…>` (20, at most two per first reason value + its leading id)
  - `Suggestions::isShown(int $profileId, string $kind, int $tmdbId): bool` (in the list, the wanted list or the marks)
  - `Suggestions::hasList(int $profileId): bool`
  - service `suggestions`, `suggestionBuilder`

- [ ] **Step 1: Write the failing tests** (`SuggestionBuilderTest extends BrowseTestCase`, with `tmdb_candidates` rows inserted directly):
  - `testATitleOnTheServerIsNotSuggested`: candidate 604 is also a matched movie with a file in Ana's library → not stored.
  - `testATitleInALibraryTheAccountCannotSeeIsSuggested`: 604 is only in Bob's library → suggested to Ana; Bob's watching of it gives Ana no signal.
  - `testMarkedAndWantedTitlesNeverReturn`: hide 605 after the build → `page()` leaves it out at once; rebuild → not stored.
  - `testARecordThatExpiredIsLeftOut`.
  - `testUnreleasedAdultAndFewVotesAreLeftOut`: release date tomorrow; `adult`; 49 votes.
  - `testColdStartUsesTheLibrary`: no history, two library titles recommending 604 → 604 suggested.
  - `testMissingLookupsAreReported`: a top person without fresh filmography is in `wantedLookups`.

- [ ] **Step 2: Run**. Expected: FAIL.

- [ ] **Step 3: Implement.** Module registration as listed under Files; `ModuleDependenciesTest` and `ModuleFileLocatorTest` must pass.

- [ ] **Step 4: Run** the test, `tests/feature/ModuleDependenciesTest.php`, `tests/feature/ModuleFileLocatorTest.php`. Expected: PASS.

- [ ] **Step 5: Commit**: `Discovery module: suggestions stored per profile`.

---

### Task 8: The `build_suggestions` job, its triggers and the daily cap

**Files:**
- Create: `modules/Discovery/Jobs/BuildSuggestionsJob.php`, `modules/Discovery/Jobs/ScheduleSuggestionsJob.php`, `modules/Discovery/Config/Registrar.php`, `modules/Discovery/Config/Events.php`, `modules/Discovery/Services/LookupBudget.php`
- Modify: `app/Autoload/ModuleFileLocator.php`
- Test: `modules/Discovery/Tests/BuildSuggestionsJobTest.php`

**Interfaces:**
- Consumes: `SuggestionBuilder::build()`, `personLookup` (a new `PersonLookup::requestInBackground(int $personTmdbId): bool` that queues on the default queue; add it in this task, looking the person up by TMDB id), `CandidateLookup::request()`, `JobQueue::push(..., delaySeconds:, dedupeKey:)`, `TasteChanged::EVENT`, `TasteMarks` (wanted cleanup).
- Produces: job types `build_suggestions` (`{profile_id: int}`, `dedupeKey` `build_suggestions:{id}`) and `schedule_suggestions` (daily, `everyMinutes` 1440, priority -10); `LookupBudget::take(int $profileId, int $wanted): int` (how many of today's 200 remain, consumed atomically like `TitleRequests::add`); `Suggestions::requestBuild(int $profileId): void` used by pages.

- [ ] **Step 1: Write the failing tests:**
  - `testAMarkQueuesOneBuildAMinuteLater`: two marks → one queued `build_suggestions` job due in 60 s.
  - `testTheBuildQueuesLookupsWithinTheCap`: 250 missing lookups → 200 queued today, the job re-queued itself with a 600 s delay; tomorrow (`Time::setTestNow`) the rest.
  - `testWithoutATokenNothingIsQueuedOrBuilt`.
  - `testAWantedTitleThatArrivedLeavesTheList`: want 604, add a matched movie 604 with a present file to Ana's library, build → `wanted()` empty.
  - `testTheDailyScheduleBuildsOnlyActiveProfiles`: a profile with a mark 10 days ago is queued, one idle for 40 days is not.

- [ ] **Step 2: Run**. Expected: FAIL.

- [ ] **Step 3: Implement**, with the job's error handling copied from `FetchPersonJob`.

- [ ] **Step 4: Run** the test and the Fast suite. Expected: PASS.

- [ ] **Step 5: Commit**: `Discovery: build_suggestions, its triggers and the daily lookup cap`.

---

### Task 9: Discover, Wanted and Hidden pages, covers and the Home row

**Files:**
- Create: `modules/Discovery/Config/Routes.php`, `modules/Discovery/Controllers/DiscoverController.php`, `modules/Discovery/Views/{discover,wanted,hidden,suggestion}.php`, `modules/Discovery/Language/{en,ro}/Discovery.php`, `public/assets/js/discover.js`
- Modify: `modules/Browse/Services/HomeContent.php`, `modules/Browse/Controllers/HomeController.php`, `modules/Browse/Views/home.php`, the account menu in `app/Views/layouts/main.php` (or the component it includes), `public/assets/css/app.css`, `app/Autoload/ModuleFileLocator.php`
- Test: `modules/Discovery/Tests/DiscoverPagesTest.php`

**Interfaces:**
- Consumes: `Suggestions` (Task 7), `TasteMarks` (Task 1), `CandidatePosters::bytes()`, `Suggestions::requestBuild()` (Task 8), `Browse\Views\row` for the Home row (cards built from the items; the card links to `/suggestions#s-{kind}-{id}`).
- Produces routes (filter `profile`): `GET suggestions` (`?kind=movie|show`, `?page=`), `GET suggestions/wanted`, `GET suggestions/hidden`, `POST suggestions/mark` (fields `kind`, `tmdb_id`, `action` = `want|liked|disliked|hide|restore|unwant`, `from`), `GET suggestions/cover/(:segment)/(:num)/(:segment)` (kind, TMDB id, file). `HomeContent::discoverRow(Actor $actor, int $profileId): list<Card>`; `home.php` gets `$discover` as the last row (`id` `row-discover`, link to `/suggestions`).

- [ ] **Step 1: Write the failing tests** (`DiscoverPagesTest extends BrowseTestCase`):
  - `testThePageListsSuggestionsWithTheirReason`: section heading and reason line contain the liked title's name and the actor's name; TMDB link present; IMDb link only when `imdb_id` is set.
  - `testEachButtonRemovesTheSuggestion`: for each of `want`, `liked`, `disliked`, `hide` → redirect with an *Undo* message; the item is gone from `/suggestions`; `want` puts it on `/suggestions/wanted`; `liked` stores `TitleMark::Like`.
  - `testRestoreAndUnwantUndo`.
  - `testAnIdNeverShownCannotBeMarked`: `tmdb_id` 999999 not in the list, wanted or marks → 404.
  - `testTheCoverIsServedOnlyForTheAccountsOwnCandidates`: Ana's suggestion's cover → 200 with `image/jpeg` (fake downloader); same file for Bob, who does not have that suggestion → 404; a path not of that record → 404.
  - `testWithoutAListThePageQueuesABuildAndSaysSo`.
  - `testWithoutATokenThePageSaysTmdbIsNotSetUp`.
  - `testHomeEndsWithTheDiscoverRow`: `row-discover` is after the last genre row; at most two cards share a first reason; absent when there are no suggestions.
  - `testTheWantedPageSaysTheAdministratorSeesIt`.

- [ ] **Step 2: Run**. Expected: FAIL.

- [ ] **Step 3: Implement.** Sections as §10 lists them, a title in the section of its first reason only. Forms work without scripts; `discover.js` (ES module, loaded with `asset()`) submits with `fetch`, removes the card and shows *Undo* in place, keeping keyboard focus on the next card. Score bars are `<meter>`-like divs with a visible number for screen readers. 40 per page with the existing `Browse\Views\pager`.

- [ ] **Step 4: Run** the test, `tests/feature/UiStringsTest.php`, `tests/feature/SecurityHeadersTest.php`, `modules/Browse/Tests`. Expected: PASS.

- [ ] **Step 5: Look at it in the browser** (`docker compose up -d --build --wait`, development sign-in): Home's last row, `/suggestions` on desktop and at 375 px, a hide with *Undo*, the wanted list. Fix what looks wrong against UI-UX's style.

- [ ] **Step 6: Commit**: `Discover, wanted and hidden pages, and the Discover row on Home`.

---

### Task 10: What members want, for the administrator

**Files:**
- Modify: `modules/Admin/Controllers/RequestController.php`, its view, `modules/Admin/Language/{en,ro}/Admin.php`
- Test: `modules/Admin/Tests/WantedTitlesTest.php`

**Interfaces:**
- Consumes: `TasteMarks::wantedByAll()`, `CandidateFacts::records()`.
- Produces: a section *Wanted by members* on `/admin/requests`: name, year, kind, how many want it, TMDB and IMDb links; most wanted first; no member names.

- [ ] **Step 1: Write the failing tests:** an administrator sees a title two members want with "2"; a member gets 403/404 on the page as today; a title with no record shows its TMDB id and link only.
- [ ] **Step 2: Run**. Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the test and `modules/Admin/Tests`. Expected: PASS.
- [ ] **Step 5: Commit**: `Admin: titles members want`.

---

### Task 11: Documents

**Files:**
- Modify: `docs/REQUIREMENTS.md` (§5 drops recommendations; new requirements `DSC-01` likes and dislikes, `DSC-02` suggestions of absent titles with reasons, `DSC-03` hide and seen marks, `DSC-04` wanted list; a note on ACT-02), `docs/UI-UX.md` (Principles: the owner's decision of 2026-12-21; Screens: Discover, Wanted, Hidden, the Home row, the buttons), `docs/ARCHITECTURE.md` (a *Discovery* flow in §4), `docs/DATABASE.md` (the new tables, columns and rules), `docs/SECURITY.md` (outbound line of §9), `docs/API.md` (nothing new; say the pages are web only), `ROADMAP.md`, `TASKS.md` (the tasks, checked), `CHANGELOG.md`

- [ ] **Step 1: Write** each change from the spec, in the documents' own style; keep **(validate)** only where Task 3 did not settle it, and on the weights.
- [ ] **Step 2: Run** the whole suite: `docker compose exec php vendor/bin/phpunit`. Expected: PASS.
- [ ] **Step 3: Commit**: `Documents: likes, dislikes and discovery`.
