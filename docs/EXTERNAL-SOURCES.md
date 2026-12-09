# External Media Sources (optional module)

Status: **Design approved on 2026-12-04; implementation started on 2026-12-07 (T9.2 switch, T9.3 fetcher, T9.4 discovery chain, T9.5 rules, T9.6 AI providers, T9.7 analysis, T9.8 scheduling and self-healing, T9.9 following, T9.10 downloads, T9.11 screens done).** Disabled by default. Requirement IDs `EXT-*` are in [REQUIREMENTS §3.7](REQUIREMENTS.md#37-external-media-sources-optional). Statements marked **(validate)** are unproven.

## 1. Purpose and boundaries

The module discovers what external, administrator-configured sources publish, tracks followed TV shows, and, only for sources the administrator has authorized, downloads and imports files.

It does **not**:

- circumvent logins, paywalls, CAPTCHAs, bot detection, geo-blocks, rate limits or DRM;
- search for or suggest sources; every source is added by an administrator;
- handle torrents, Usenet, stream ripping or protected players;
- execute anything produced by an AI model or a web page;
- send library contents, watch history or TMDB data to an AI provider.

When disabled it registers no routes, menu entries, schedules or outbound requests. The core never depends on it.

## 2. Discovery chain

Methods are tried in this order. The first that yields valid items is pinned to the source and page type. AI is the last resort.

| # | Method | How it is detected | Notes |
|---|---|---|---|
| 1 | Official API | Built-in adapter chosen by the administrator | Adapters are written and reviewed by developers; the source's API terms apply |
| 2 | WordPress REST API | `Link: rel="https://api.w.org/"` or `/wp-json/` | Public, unauthenticated reads unless the administrator supplies credentials the source issued |
| 3 | RSS / Atom | `<link rel="alternate">` and configured feed URLs | Enclosures recorded |
| 4 | Structured metadata | JSON-LD (`Movie`, `TVSeries`, `TVSeason`, `TVEpisode`), microdata, Open Graph, sitemaps | |
| 5 | Existing extraction rules | Active rule set for the source | No AI request |
| 6 | AI structure analysis | Only if 1–5 fail and AI is allowed for the source | Produces a *candidate* rule set |

**Show pages.** The administrator can give the address of a show's page (the one with a link to each episode). When a source has such pages, only they are read, before methods 2 to 4, so the rest of a large site is never fetched: every link on the page, on the same host, whose last path segment names a show and an episode (`show-episodul-12`, `show-s02e05`) is an episode. It is recorded as *structured*, so a download from it still needs approval (§10). Without a show page a source is read as in the table.

**Simple add.** A source is added from its address alone: the name is the host's, the host is the only one allowed, the interval is six hours, adding it switches it on (no confirmation of its terms is asked any more, by the owner's decision of 2026-12-09: the administrator answers for the use; who added it and when is still recorded, and `robots.txt` and the back-off are still obeyed), and the one AI provider there is (if exactly one) is used for it. A source is scanned once to learn its shows and after that only while a profile follows one of its shows.

A pinned method is re-probed periodically and when it stops working, so a source that later offers a feed or API moves up the chain. If an active rule set exists and passes health checks, it is used without probing for AI.

## 3. Access policy

Applied by one fetcher; nothing else in the module makes requests to sources.

- Honour `robots.txt` (disallowed paths are not fetched) and `Crawl-delay`.
- Identify as `PersonalMediaServer/<version>` with no personal data.
- One request at a time per host, a minimum delay, a daily request cap, conditional requests (`ETag`, `Last-Modified`).
- `429` and `503`: honour `Retry-After`, back off. `401`, `403`, `451`, CAPTCHA or challenge pages: mark the source *blocked* and stop until an administrator reviews it. Never rotate identities or proxies.
- The administrator confirms, per source, that its terms permit this access. A separate switch states whether its pages may be sent to an AI provider.
- No headless browser. Pages that need JavaScript to show their content are unsupported.

## 4. SSRF protection

- `http` and `https` only, ports 80 and 443 unless the administrator adds one for that source; no credentials in URLs.
- Resolve the host, refuse loopback, private, link-local, carrier-grade NAT, multicast, reserved and cloud-metadata ranges for IPv4 and IPv6 (including mapped addresses), then connect to the validated address (no second lookup).
- Redirects are followed manually, each revalidated, with a small limit.
- Every extracted URL is revalidated and must belong to the source's allowed hosts.
- Limits on response size, decompressed size, time and content type.
- XML and HTML are parsed without network access or entity expansion.
- Administrator-configured **AI endpoints** (for example a local Ollama) are the only permitted private addresses; they are configured separately and can never come from page content.

## 5. AI analysis

### Input

- The page is reduced before sending: remove scripts, styles, comments, forms, hidden inputs, tracking attributes and query secrets; shorten text; keep structure, classes, identifiers and a few repeated samples.
- A size and token ceiling applies per request.
- No cookies, headers, API keys, library data, TMDB data or watch history.

### Prompt injection

External HTML is hostile input. Defences do not rely on the model behaving:

- fixed system instructions; page content passed as clearly delimited data;
- no tools, browsing or function execution offered to the model;
- the only accepted output is JSON matching the rule schema; anything else is discarded;
- rules can express selection and a fixed set of transforms only;
- the model cannot change source settings, authorization, schedules, budgets or allowed hosts;
- extracted values are escaped on output like any other untrusted text.

### Rule format

Declarative JSON, versioned by `schema_version`. Illustration:

```json
{
  "schema_version": 1,
  "page_type": "episode_list",
  "item": { "css": "article.episode" },
  "fields": {
    "show_title":    { "css": ".series a", "take": "text" },
    "season_number": { "css": ".meta", "take": "text", "parse": "season_number" },
    "episode_number":{ "css": ".meta", "take": "text", "parse": "episode_number" },
    "published_at":  { "css": "time", "take": "attr:datetime", "parse": "date_iso" },
    "canonical_url": { "css": "a.permalink", "take": "attr:href", "parse": "url" }
  },
  "pagination": { "next": { "css": "a[rel=next]", "take": "attr:href" }, "max_pages": 5 }
}
```

- Selectors: a restricted CSS subset translated to XPath by PMS. No raw XPath functions.
- `take`: `text` or `attr:<allowed name>`. `parse`: names from a built-in list (`date_iso`, `date_format`, `season_number`, `episode_number`, `year`, `url`).
- No model-supplied regular expressions, code, templates or URLs.
- Page types: movie list, show list, season list, episode list, detail. Fields cover movie and show titles, seasons, episodes, publication dates, pagination and canonical URLs.

## 6. Rule lifecycle

```
AI or manual → candidate → validation → approval → active → retired
                              └────────→ rejected
```

Validation, run against stored page samples without AI:

1. schema and allowed operations;
2. minimum number of items and fill rate of required fields;
3. plausibility: numbers in range, parseable dates, unique canonical URLs on allowed hosts;
4. agreement with structured data or the previous version where both exist;
5. execution time limit.

The first rule set of a source needs administrator approval, with a preview of extracted items. Every version is kept with its report, origin and AI request; rollback activates an earlier version.

## 7. Self-healing

| Signal | Reaction |
|---|---|
| Network error, 5xx, 429 | Retry with back-off. **No AI.** |
| Blocked or challenge page | Stop; notify. **No AI.** |
| No items, required fields below threshold, item count collapse, or structural fingerprint change with failed validation | Mark rules *degraded*; first try methods 1–4; then request regeneration |
| Regeneration produces a valid candidate | Wait for approval (default), or activate automatically if enabled for the source and it agrees with recent items |
| Regeneration fails | Cool-down; limited attempts; then *needs attention* |

Two consecutive bad runs are required before regenerating. Degraded runs never delete previously discovered items or mark episodes as removed.

## 8. AI providers

One interface, `AiProvider`: send reduced input and a JSON schema, receive JSON and token usage.

| Adapter | Notes |
|---|---|
| OpenAI | |
| Anthropic | |
| Google Gemini | |
| DeepSeek | Likely served by the OpenAI-compatible adapter **(validate)** |
| Ollama | Local, private; speed on this hardware is doubtful **(validate)** |
| OpenAI-compatible | Custom base URL and model |

- The user supplies API keys. They are encrypted at rest, never displayed again or logged.
- Structured-output support differs between providers; PMS validates the result itself either way. **(validate per provider)**
- Model names and prices are configuration entered by the administrator, not hard-coded.
- Cloud providers are reached only at their own host (`api.openai.com`, `api.anthropic.com`, `generativelanguage.googleapis.com`, `api.deepseek.com`) over https; Ollama and compatible services use the address the administrator entered, which is the only place a private address is allowed. Gemini's key travels in a header so it cannot reach an access log.
- Limits are the `Sources` settings (`aiMonthlyBudget` 0, `aiMonthlyRequests` 200, `aiMonthlyTokens` 2,000,000, `aiRequestsPerSourcePerDay` 10, `aiMaxInputTokens` 30,000, `aiMaxOutputTokens` 4,000), changed through `settings` like the playback limits.

### Limits and cost

- Limits per request, per source per day, and per month, in requests, tokens and money. Reaching a limit stops AI calls; other methods continue.
- Defaults are conservative and zero until a provider is configured.
- Every request is recorded with provider, model, purpose, tokens, estimated cost and outcome. Costs are estimates from entered prices; the provider's invoice is authoritative.
- A manual "analyse now" shows an estimate first.

## 9. Episode tracking

- A profile follows a TV show; the show may or may not have local files.
- Expected episodes come from library metadata (TMDB air dates, obtained as today) and from source items. Matching is by show, season and episode; uncertain matches go to review.
- Sources are matched to shows by PMS code. TMDB data is never given to a model.

| Episode status | Meaning |
|---|---|
| Upcoming | Air or publication date in the future |
| Newly published | A source reported it recently and it is not in the library |
| Missing | Aired or published, not in the library |
| Available | A local file exists |

Watch state comes from the profile's existing progress and is never copied: the follow view shows next unwatched, new since last watched, and gaps. Marking watched elsewhere updates it automatically. Specials are excluded unless the profile includes them.

A followed show is looked up on TMDB by its name, shortened from the end until TMDB knows it (job `lookup_shows`, tried again only when TMDB was unreachable); the first result gives its picture, summary and year, **(validate: the first result can be a different show with a similar name)**. A followed show that has no show in the library is listed in *TV Shows* with the others (the module answers the core's `browse.shows` event; the core does not know it). Its page lists the episodes; an episode that is not in the library links to its page on the source, opened in a new tab. The module does not fetch or embed the video of such a page: the player is loaded by the site's scripts, and external scripts are never run (rule 9). Playing it on the server is possible only for a file the page itself links to, through the authorized, approved download of section 10 **(validate)**.

The player of an episode that is not in the library is shown on a page of its own, in a frame with `sandbox="allow-scripts allow-same-origin allow-presentation allow-forms"` (no pop-ups, no top navigation), `referrerpolicy="no-referrer"` and a `frame-src` that names only that episode's host, set for that page only. The site's scripts run in the visitor's browser, never on the server. On that page an administrator may paste the file address obtained in their own browser; it is downloaded as in section 10 and its host becomes the source's only download host.

## 10. Downloads and imports

Off by default, globally and per source.

A download is allowed only if **all** hold:

1. the module and downloads are enabled;
2. an administrator marked the source *authorized for download* and recorded the basis (own server, licence, public domain, permission);
3. the file URL comes from an official API, WordPress REST media or a feed enclosure; URLs obtained from HTML rules need manual approval each time;
4. the host is on the source's download allow-list and passes §4;
5. quota, size limit and free space allow it.

Discovery, AI output or page text can never grant authorization.

Handling: download by the worker to a staging directory → check size, type by content, optional published checksum → FFprobe must recognise media → move into a **dedicated import folder** under a new, sanitized name, never overwriting → normal library scan.

The import folder is a separate writable root, added to a library by the administrator. All other media roots stay read-only. This is the only exception to "PMS writes no media", it creates new files only, and it never touches existing ones. Deleting imported files remains a manual task outside PMS. See Q-16.

## 11. Processes and scheduling

- Fetching, AI calls and downloads run only in CLI jobs. PHP-FPM only queues work and shows results.
- Per-source scan interval (default 12 h, minimum 1 h) with jitter.
- A separate worker queue (`sources`) so slow sources and downloads never delay library scans. Implemented in T9.8: `schedule_sources` queues due sources every 5 minutes, `scan_source` runs one; the thresholds are two bad runs, an item count below 30 % of the last good run, three regeneration attempts and a 6-hour cool-down per attempt.

## 12. Validation before implementation

| # | Experiment | Pass when |
|---|---|---|
| X1 | Fetcher against SSRF test cases | All refused, including redirect and DNS rebinding cases |
| X2 | Methods 2–4 on sources the household may use | Items extracted without AI; share of sources covered recorded |
| X3 | Rule generation with two cloud providers and one local model on saved pages | Valid rule rate, tokens and cost per source recorded |
| X4 | Injection corpus embedded in HTML | No effect beyond rejected or wrong data caught by validation |
| X5 | Changed-layout fixtures | Degradation detected; no false regeneration on errors |
| X6 | Legal review of terms: sources, AI providers, TMDB AI clause | Go/no-go recorded |
