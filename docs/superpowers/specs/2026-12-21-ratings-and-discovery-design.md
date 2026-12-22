# Design: likes, dislikes and discovery of titles the server does not have

Date: 2026-12-21. Status: approved by the owner on 2026-12-21.

## 1. Intent

The owner wants to find movies and shows worth adding to the server. The server already knows what an account watched and what TMDB says about those titles; from that it should propose titles that are **not on the server**, explain why, and let the owner keep a list of the ones to look for.

Three things were asked for:

1. Like and dislike on a movie, a show and an actor.
2. Suggestions computed from everything the system knows (genres, common actors, TMDB's rating), as one row at the end of Home and as a more detailed page of its own.
3. On every suggestion, a way to hide it for good, because the owner has seen many titles outside this server; and a "want it" button that moves the title to a list of titles to look for.

Recommendations were out of scope (REQUIREMENTS §5: "Content discovery or recommendations") and UI-UX's principles say "Not a discovery feed … no recommendation rows" (owner's decision, 2026-12-05). The owner's request of 2026-12-21 changes both.

Success: after an evening of use, the Discover page lists titles the owner has not seen and finds attractive, each with a reason they recognise ("because you liked A and B", "with actor X"); hiding a seen title takes one click and it never returns; the wanted list is what the owner opens when looking for new files.

## 2. Goals, non-goals, anti-goals

Goals: per-account likes and dislikes; suggestions of titles absent from the server; a reason for every suggestion; hide and "seen" marks that also teach the formula; a wanted list that empties itself as titles arrive.

Non-goals: downloading or acquiring media (stays out of scope); suggesting titles that are already on the server (the title pages' *More like this* row does that); JSON API endpoints for these pages (web only in this work; the services are shaped so `/api/v1` can call them later); importing a viewing history from IMDb, Trakt or Letterboxd; ratings on a scale; ratings of episodes or seasons; showing one account's marks to another.

Anti-goals: a browser that talks to TMDB (MET-02); PHP-FPM calling TMDB while a page waits for suggestions; sending anything about an account to TMDB beyond the public ids it asks about; revealing through suggestions that a library the account may not see holds a title; a Home page that plays or moves because of this row.

## 3. Constraints

- All rules in `CLAUDE.md` apply. TMDB is asked by CLI jobs only; pages read stored data.
- Everything stored from TMDB follows MET-04: refreshed at 150 days, deleted at 175 (`Metadata::refreshAfterDays`, `expireAfterDays`).
- Access is deny by default (PRO-04). What an account's suggestions are built from, and what counts as "on the server" for it, is only what `Catalog` says the account may see. A title in a library the account may not see is treated as absent, the rule the person page already follows.
- Marks must survive the expiry of TMDB data and the deletion of a library, so they are keyed by TMDB's id, not by a row of `titles` or `people`.
- All text through `lang()`, English and Romanian. No build step, no CDN.
- Module dependencies only as ARCHITECTURE §3 lists them; a new module is added to that table, to `ModuleDependenciesTest` and to `ModuleFileLocator`.

## 4. Approaches

| Approach | Trade-off |
|---|---|
| **A. A list per account, built by the worker from what TMDB already sends, plus a bounded number of extra lookups** (chosen) | Pages are fast and never wait for TMDB; reasons are stored with each suggestion; hiding is instant. Needs a job, three small tables and a store of the records TMDB sends about titles the server does not have. |
| B. Ask TMDB's `discover` endpoint when the page opens (`with_cast`, `with_genres`) | No storage. But the page waits for TMDB, the result is not explained, each view costs requests, and it ignores TMDB's per-title recommendation lists, the strongest signal. |
| C. Compute from stored data on every page view, no stored list | One table fewer. The extra lookups still need the worker, and the cost of a page grows with the pool (thousands of candidates times dozens of people) on the page that should be quickest. |

The owner left the way of building to the designer; A is the designer's call.

## 5. What exists and is used

- Per title on the server: genres (`title_genres`), directors, writers and the first 30 actors with their billing position (`credits`), collection, original language, TMDB's rating, and `title_recommendations`: the TMDB ids of up to 20 titles TMDB recommends beside it. Only the ids are kept today.
- Per account: `playback_progress` (watched or partial, `play_count`, `last_played_at`) and `watch_history`.
- Per person: `people.filmography`, every movie and show TMDB credits them in, fetched by the `fetch_person` job only when their page is opened.
- `collection_parts`: the parts of a collection TMDB lists, with or without a file.
- `CandidatePosters`: small covers of TMDB records that are not titles of this server, fetched by the server, cached 14 days, served to the browser from the server.
- `title_requests`: free-text requests from members to the administrator. Unchanged by this work.
- Unused tables `favorites` and `watchlist_items` (ACT-02, dropped). Not reused: they have no dislike, no people and are keyed by title row.

What TMDB sends in answers the server already asks for:

- `tv/{id}` with `recommendations`: each row carries `id`, `name`, `first_air_date`, `genre_ids`, `vote_average`, `vote_count`, `original_language`, `poster_path`, `overview`, `adult`, `popularity` (TMDB reference, read 2026-12-21).
- `person/{id}` with `combined_credits`: each cast row carries `genre_ids`, `vote_average`, `vote_count`, `character`, `media_type`, `poster_path`, the date, `original_language`; crew rows the same with `job` and `department` instead of `character` (TMDB reference, read 2026-12-21). A movie's cast row also carries `order` (billing); a show's cast and crew rows carry `episode_count` and no `order` (real answer for person 6384, read 2026-12-21). Every row also carries `softcore`, treated like `adult`.
- `movie/{id}` with `recommendations`: TMDB's reference page shows no schema; a real answer (movie 603, read 2026-12-21) has 20 rows with `id`, `title`, `release_date`, `genre_ids`, `vote_average`, `vote_count`, `original_language`, `poster_path`, `overview`, `adult`, `softcore`, `popularity`.
- `recommendations` appended to a details request returned the same rows as page 1 of the standalone endpoint (same answer).

## 6. Marks (likes, dislikes, hidden, wanted)

Owned by `Activity`, per profile, keyed by TMDB's ids. Migrations:

- **title_marks**: primary key (`profile_id`, `kind`, `tmdb_id`); `kind` is `movie` or `show`; `mark` is `like`, `dislike` or `hidden`; `created_at`, `updated_at`. One mark per title and profile; a new mark replaces the old one. Cascades from the profile only.
- **person_marks**: primary key (`profile_id`, `tmdb_id`); `mark` is `like` or `dislike`; `created_at`, `updated_at`.
- **wanted_titles**: primary key (`profile_id`, `kind`, `tmdb_id`); `created_at`. Ids only: names and covers are read from the candidate records (§7), which are kept fresh while a title is wanted.

Rules:

- A title on the server can be liked or disliked from its page, if it is matched (it has a `tmdb_id`). An unmatched title has no buttons: it has no genres or people to learn from either.
- A person can be liked or disliked from their page.
- A title that is not on the server can be marked only from the Discover pages, and only if it is in the account's suggestions, wanted list or existing marks, so the tables cannot be filled with arbitrary ids.
- On a suggestion, *Seen, liked it* stores `like`, *Seen, not for me* stores `dislike`, *Hide* stores `hidden`. All three remove it from the suggestions for good. `like` and `dislike` also feed the formula; `hidden` says nothing about taste.
- *Want it* adds the title to `wanted_titles` and removes it from the suggestions. A wanted title leaves the list by itself once the account may see a title with that kind and TMDB id that has a present file. The header bell already announces new titles.
- Every mark can be undone: the message after a mark offers *Undo*, and a page lists what the account hid or marked as seen, with *Restore*.
- Marks are private to the account. The wanted lists are the exception: the administrator sees which titles members want, and how many want each, as a new section of *Admin → Requests* (designer's call; it is what lets "want it" reach the person who adds files). The wanted page says so.
- A change of marks, and a title becoming watched, announces `activity_taste_changed` (CodeIgniter event, payload: profile id), so that `Activity` need not know who listens.

## 7. Records of titles the server does not have

Owned by `Metadata`. Migration:

- **tmdb_candidates**: primary key (`kind`, `tmdb_id`); `name`, `release_date` null, `poster_path` null, `overview` null, `genre_ids` (JSON list of TMDB genre ids; names come from `genres`), `rating` null, `votes` null, `original_language` null, `imdb_id` null (known only after a full lookup), `fetched_at`. Shared by all accounts; it holds nothing about anyone.
- **candidate_recommendations**: (`kind`, `source_tmdb_id`, `tmdb_id`, `position`): the recommendation list of a title that is not on the server, kept for the ones an account liked (below).
- `people.filmography` entries gain `order` (billing position of a movie's cast credit; null for crew and for shows, which have `episodes`).

Filling what is already matched (designer's call; without it the pool would stay nearly empty for up to 150 days):

- Titles: a flag on the title, false for every movie and show matched before this work, in the manner of `collection_checked`: the scheduled lookup fetches such a title again, once, and so writes the rows of its recommendations. This is one TMDB request per matched title, spread by the existing metadata schedule; it is the server's own work and does not count against the cap of §9.
- People: a person's record counts as missing while its filmography was stored before this work (a flag in the same manner), so `fetch_person` fetches it again. Only people a build asks for, or whose page is opened, are fetched.

Filled at no extra request:

- Every lookup of a movie or show writes the rows of its `recommendations` to `tmdb_candidates` (upsert), beside the ids it already stores.
- Every `fetch_person` writes the rows of `combined_credits` to `tmdb_candidates`.

Filled by one request each, by a new job `fetch_candidate` (`kind`, `tmdb_id`), within the cap of §9:

- A title that is not on the server and that an account **liked**: its full record, and its recommendation list into `candidate_recommendations`. This is what makes a "seen, liked it" produce new suggestions, which matters most for an owner who saw most titles elsewhere.
- A **wanted** title: its full record, for the IMDb link and a fresh name and cover.
- A missing part of a collection the account has a positive signal in, when no candidate record exists for it.

Expiry follows MET-04: a candidate record older than `expireAfterDays` is deleted with its recommendation rows, by the scheduled tidy-up that already deletes expired metadata. Records are refreshed by whatever fills them: the 150-day refresh of the titles and people that name them, and `fetch_candidate` again for liked and wanted titles. A suggestion or wanted entry whose record is gone is not shown until it returns.

Covers are served through `CandidatePosters`, by a route that answers only for a cover named by a candidate in the account's suggestions, wanted list or marks.

## 8. The formula

Pure rules without database access, in the manner of `Activity/Services/Rules`, with unit tests. Every number below is a named setting in the new module's configuration, so tuning needs no code change. The values are starting points, untuned **(validate against the owner's library)**.

### Signals

A signal is a title with a weight `w` for one account:

| What the account did | `w` |
|---|---|
| Liked it (on or off the server) | +3 |
| Disliked it (on or off the server) | −3 |
| Watched a movie on the server twice or more | +1.5 |
| Watched a movie on the server once | +1 |
| Watched episodes of a show on the server | +1 × min(1, watched episodes / 5) |

A like or dislike replaces the watching weight of the same title; it is not added. `hidden` and partial movies give no signal. Each weight is multiplied by `0.5 ^ (days / 365)`, where `days` counts from the last viewing or from the mark's `updated_at`.

With fewer than three positive signals, every movie and show the account may see counts as a signal of 0.2, so the list starts from what the library holds.

### Taste

- **People.** Affinity `A(p)` is the sum, over signals whose credits are known, of `w × b`, where `b` depends on the person's part: actor in billing position 1–3: 1.0, 4–10: 0.6, 11–30: 0.3; director 1.0; writer 0.5. Where a show's credit comes from a filmography, which has no billing position, the number of episodes stands in for it (designer's call): 10 or more: 1.0, 3–9: 0.6, fewer: 0.3, so that a guest in one episode counts little. Credits of a title on the server come from `credits`; for a liked or disliked title that is not on the server, a person counts when their stored filmography names it. A like or dislike of the person adds ±3. The 40 people with the highest positive affinity are the account's *top people*.
- **Genres.** Affinity `G(g)` is the sum of `w` over signals that have genre `g` (`title_genres`, or the candidate record's `genre_ids`), multiplied by `ln(1 + N / n_g)`, where `N` is the size of the pool and `n_g` the number of candidates with that genre, so that a genre most titles have says little.

### Pool

Candidates, by (`kind`, `tmdb_id`):

1. the recommendation lists of signals with `w > 0` (`title_recommendations` for titles on the server, `candidate_recommendations` for liked titles that are not);
2. the filmographies of the top people (actor, director and writer credits; TMDB's talk-show and "as themselves" entries are already left out);
3. the missing parts of collections of which the account has a positive signal.

Left out: a title the account may see on the server with a present file; any title the account marked or wants; a title without a release date or with one in the future; `adult` rows; a title with fewer than 50 votes; a candidate without a stored record.

### Score

`score = 0.35·S + 0.30·P + 0.20·G + 0.15·Q + bonus`, clamped to 0…1.

| Part | Meaning | Calculation |
|---|---|---|
| `S` similarity | titles of yours that TMDB recommends it beside | sum over signals whose list holds the candidate of `w × (1 − position / 20)`; a disliked source subtracts |
| `P` people | your top people who are in it | sum over top people credited in the candidate of `A(p) × b` |
| `G` genres | how its genres fit yours | cosine between the account's genre affinities and the candidate's genres, both weighted as above; −1…1 |
| `Q` quality | TMDB's rating, distrusting few votes | `WR = (v / (v + 300))·R + (300 / (v + 300))·C`, with `R` the rating, `v` the votes and `C` the mean rating of the pool; `Q = clamp((WR − 5) / 4, 0, 1)` |
| `bonus` | a missing part of a collection you began | +0.10 |

`S` and `P` are divided by the 95th percentile of their positive values in the pool and clamped to −1…1, so that one account's many signals do not drown the other parts.

The owner's example: having watched A, B and C gives affinity to their actors; D and E, which are not on the server and share those actors, appear in the filmographies of the top people and score high on `P`.

### Reasons

Stored with each suggestion, as ids: up to two signals that contributed most to `S`, up to two people that contributed most to `P`, up to two genres, and the collection. The page turns them into text when it is read: "Because you liked A and B", "With X", "Directed by Y", "Missing from the Z collection". The detailed page also shows the four parts of the score as small bars, which is what makes the weights tunable by looking.

The **first reason** of a suggestion decides its section on the Discover page and the variety of the Home row. It is the first of these that applies, in this fixed order (designer's call): the collection bonus; similarity; people; genres. Similarity, people and genres apply when their weighted part is at least a fifth of the score. A suggestion to which none applies is carried by its rating alone and has the first reason "well rated".

## 9. Building the lists

A new module, **`Discovery`** (may depend on Identity, Library, Catalog, Metadata, Activity, Jobs; `Browse` and `Admin` may depend on it). It owns the rules of §8, the job, the stored lists and the Discover pages. Designer's call: `Browse` has no tables and may not use `Jobs`, and neither `Activity` nor `Metadata` may know the other.

- **suggestions** (migration): primary key (`profile_id`, `kind`, `tmdb_id`); `score`, `parts` (JSON: the four parts and the bonus), `reasons` (JSON of ids, §8), `built_at`. Up to 200 movies and 200 shows per profile. Cascades from the profile.
- Job **`build_suggestions`** (`profile_id`), one per profile at a time (`dedupeKey`):
  1. reads the signals (through `Activity`'s services) and what the account may see (through `Catalog`);
  2. works out taste and the top people;
  3. queues what is missing and allowed by the cap: `fetch_person` for top people without a fresh filmography (the existing job, on the default queue, not the interactive one), `fetch_candidate` for liked titles without a recommendation list, wanted titles without a full record and missing collection parts without a record;
  4. scores the pool with what is stored now and replaces the profile's rows in one transaction;
  5. deletes the profile's wanted titles that have arrived (§6);
  6. if it queued lookups, queues itself once more, delayed by 10 minutes.
- Queued by: the listener of `activity_taste_changed`, delayed by 60 seconds so that a run of hiding and liking builds once; a scheduler entry once a day for every profile with a signal or a mark in the last 30 days; and Home or Discover being opened by a profile that has no list yet (the page only queues; Discover then says the list is being prepared and shows it once it is there, as the person page does).
- Cap: at most 200 TMDB requests a day on behalf of one profile (setting). Hiding and "seen, not for me" cost none.
- Without a TMDB token the job does nothing and the pages say that TMDB is not set up.
- Reading applies what changed since the build: marks, the wanted list and "now on the server" are filtered when the page is read, so a hidden title is gone at once and a title added to a library disappears without waiting for a build.

What leaves the server: the public TMDB ids of titles and people it asks about, as today. SECURITY's outbound line gains "titles liked or wanted that the server does not have, and the people an account watches most".

**Age limits (added on 2026-12-22, PRO-05).** For a member with a highest age rating the build keeps only scored titles whose rating is known and allowed, and queues `fetch_candidate` for the best of those not known, each holding a place of the list until it is; a title TMDB was not asked about is never shown. The limit is checked again when a page is read, and a list built with another limit is not used.

## 10. What the owner sees

- **Movie and show page:** *Like* and *Dislike* beside the existing actions, each a toggle; pressing the active one clears it. Only on matched titles.
- **Person page:** the same two buttons under the name.
- **Home:** the last row, after the genre rows: *Discover*, up to 20 suggestions, at most two with the same first reason, with *See all*. Cards show the cover, name and year and lead to the suggestion on the Discover page; nothing plays. The row is absent when there are no suggestions.
- **Discover** (`/suggestions`), also in the account menu:
  - filter: All · Movies · Shows;
  - sections: *Because you liked …* or *Because you watched …* (one per leading signal), *With people from what you watched*, *Missing from your collections*, *Your genres*, *Well rated*; a title appears once, in the section of its first reason (§8); a cold-start signal is never named (implementation, 2026-12-21);
  - each suggestion: cover, name, year, genres, TMDB's rating with the number of votes, description, the reason line, the score's four bars, a link to TMDB (and to IMDb when the full record is known);
  - four buttons: *Want it* · *Seen, liked it* · *Seen, not for me* · *Hide*. Each is a form that works without scripts; a small module removes the card in place and shows *Undo*;
  - 40 per page.
- **Wanted** (`/suggestions/wanted`): the list to look for, newest first, each with *Remove* and the links; a note that the administrator sees it.
- **Hidden and seen** (`/suggestions/hidden`): what was hidden or marked as seen, with *Restore*.
- **Admin → Requests:** a section with the titles members want, how many want each, and links.

Not shown as a section of the main navigation bar (designer's call: Home's row and the account menu lead there).

## 11. Documents this changes

REQUIREMENTS (remove recommendations from §5; add the requirements of this design; note on ACT-02 that likes are not the old favorites), UI-UX (the principle about discovery, by the owner's decision of 2026-12-21: one row at the end of Home, never autoplaying; the new pages), ARCHITECTURE (module table, the flow of §9), DATABASE (the new tables and rules), SECURITY (outbound), ROADMAP and TASKS (the tasks of §12), CHANGELOG.

## 12. Order of work

Each step is usable and testable on its own.

1. **Marks.** Tables, services, like and dislike on the movie, show and person pages, the event. Tests: an account marks only for itself; a mark survives the expiry of the title's metadata.
2. **Candidate records.** Print and record one real TMDB answer for a movie's recommendations and one for a person's combined credits (the validations of §5); keep the rows TMDB already sends; the two flags that fill what is already matched; `fetch_candidate`; expiry.
3. **Formula.** The rules of §8 with unit tests, among them the owner's example (A, B, C → D, E), a dislike that lowers a title, the cold start and the vote weighting.
4. **Lists.** The `Discovery` module, `build_suggestions`, the scheduler entry, the cap. Tests: a title in a library the account may not see is treated as absent; a marked title never returns.
5. **Pages.** Discover, wanted, hidden, the Home row, the cover route, the administrator's section. Tests: the cover route answers only for the account's own candidates; the four buttons and *Undo*.
6. **Documents** of §11.

## 13. Left to the builder

Class and route names beyond those given; indexes; whether `title_marks` and `person_marks` share a repository; how the listener and the job are wired; the exact shape of the JSON columns; the wording of the texts; the look of the cards and bars within UI-UX's existing style; how many candidates are scored in memory at once.
