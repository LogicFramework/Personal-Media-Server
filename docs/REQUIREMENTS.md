# Requirements

Status: **Approved on 2026-12-04**. Priority: `M` = must (MVP), `S` = should (1.0), `C` = could (later).

## 1. Purpose

Personal Media Server (PMS) is a lightweight, self-hosted application for organizing and streaming a personal movie and TV show collection. Priorities, in order: privacy, simplicity, usability, low resource consumption.

## 2. Actors

| Actor | Description |
|---|---|
| Administrator | Account holder who manages libraries, accounts, jobs and settings. |
| Member | Account holder who can sign in and use profiles. |
| Profile | A viewer persona under an account, optionally PIN protected. Owns all viewing data. |
| Cast device | Google TV / Chromecast receiver that fetches media with a playback grant. |

## 3. Functional requirements

### 3.1 Libraries and scanning

| ID | Pri | Requirement |
|---|---|---|
| LIB-01 | M | Libraries are of type *mixed* (movies and TV shows told apart automatically, the default), *movies* or *TV shows*, each with one or more folders. Administrators can define and manage every library; other accounts manage their own (LIB-11). |
| LIB-02 | M | Folders must be located under an allow-listed media root configured on the server. |
| LIB-03 | M | Scanning is recursive and ignores hidden files, sample files and configurable patterns. |
| LIB-04 | M | Incremental scans process only new, changed and removed files (path, size, modification time). |
| LIB-05 | M | An unavailable or unexpectedly empty folder must never cause catalog entries or watch data to be removed. |
| LIB-06 | M | Files that disappear are marked *missing*; purging them is an explicit action of the owner or an administrator. |
| LIB-07 | S | Moved or renamed files are re-linked by content fingerprint, preserving metadata and watch data. |
| LIB-08 | M | Technical stream information is read with FFprobe. |
| LIB-09 | S | Scheduled scans run automatically; manual scans can be triggered per library. |
| LIB-10 | M | Original media files and folders are never modified, renamed, moved or deleted. The optional module may only create new files in its dedicated import root (EXT-13, Q-16). |
| LIB-11 | M | A library belongs to an account and is managed from the web interface; all its profiles see it. Libraries created on the command line belong to the server and only administrators see them. |
| LIB-12 | M | An account that is not an administrator can use only folders an administrator gave it, including their sub-folders, and cannot browse the rest of the server. Taking a folder away disables the libraries built from it and deletes nothing. |
| LIB-13 | M | A library is private to its owner and administrators until shared with chosen accounts or with every account. Sharing gives viewing only. Changing access and deleting need the password again. |

### 3.2 Recognition and metadata

| ID | Pri | Requirement |
|---|---|---|
| REC-01 | M | Movies and TV episodes are recognized from file and folder names using GuessIt. |
| REC-02 | M | Season and episode numbers are identified automatically, including multi-episode files. |
| REC-03 | S | Specials (season 0), multi-part movies and multiple versions of one title are supported. |
| REC-04 | C | Absolute episode numbering and date-based episodes. |
| REC-05 | M | Low-confidence or failed matches go to a review queue instead of being guessed silently. |
| REC-06 | M | An administrator can correct a match: search TMDB, reassign files, edit season/episode numbers, ignore a file. |
| REC-07 | M | Manual corrections are never overwritten by later scans or metadata refreshes. |
| MET-01 | M | TMDB provides titles, overviews, genres, posters, backdrops, cast, episode information and the collections movies belong to. |
| MET-02 | M | Images are downloaded and served by PMS; browsers never request them from TMDB. |
| MET-03 | M | TMDB attribution (logo and notice) is shown on an About page. |
| MET-04 | M | Cached TMDB content is refreshed or purged before it is six months old. |
| MET-05 | S | The metadata language is configurable. |
| MET-06 | M | The catalog and playback keep working when TMDB is unreachable. |

### 3.3 Accounts, profiles and viewing data

| ID | Pri | Requirement |
|---|---|---|
| ACC-01 | M | Accounts sign in with username and password. There is no public self-registration. |
| ACC-02 | M | The first administrator is created from the command line, or in the browser at `/setup` with a one-time setup code that only the server operator can read (decided 2026-12-09). |
| PRO-01 | M | Multiple profiles with a name, avatar and optional PIN. |
| PRO-02 | M | PIN entry is rate limited with temporary lockout. |
| PRO-03 | S | Per-profile preferences: interface language, audio language, subtitle language and mode, list/grid view. |
| PRO-04 | C | Library and content-rating restrictions per profile. |
| ACT-01 | M | Each profile has its own playback progress and watch history. |
| ACT-02 | M | Each profile has favorites and a watchlist. |
| ACT-03 | M | Titles show as *unwatched*, *partially watched* or *watched*; shows and seasons aggregate episode state. |
| ACT-04 | M | Continue watching lists partially watched titles and the next episode of shows in progress. |
| ACT-05 | M | At the end of an episode the next one is offered, with optional autoplay. |
| ACT-06 | M | Watched state can be set or cleared manually for an episode, season, show or movie. |

State rules (configurable defaults): progress is recorded after 60 s; a title is *watched* at 90 % of its duration; otherwise it is *partially watched*.

### 3.4 Browsing

| ID | Pri | Requirement |
|---|---|---|
| BRW-01 | M | Search by title and original title, tolerant of typos and accents. |
| BRW-02 | S | Search by actor. |
| BRW-03 | M | Sort by title, year, date added, rating and last watched. |
| BRW-04 | M | Filter by library, genre, year and watch state. |
| BRW-05 | S | Filter by resolution, audio language and subtitle language. |
| BRW-06 | M | Compact list view and grid view. |
| BRW-07 | S | *Surprise me* opens a random unwatched title among those matching the current filters. |
| BRW-08 | S | Collections: movies that belong together (a trilogy, a series) are browsed as one entry next to Movies and Shows, with watch progress, a link from each movie, and search by name. Each part stays in the Movies list. |

### 3.5 Playback

| ID | Pri | Requirement |
|---|---|---|
| PLY-01 | M | Responsive web video player with seek, volume, fullscreen, keyboard and touch controls. |
| PLY-02 | M | Playback mode order: Direct Play, remux, audio-only transcode, video transcode. |
| PLY-03 | M | Video transcoding is disabled by default and requires explicit administrator opt-in. |
| PLY-04 | M | When a file cannot be played, the reason is shown (codec, HDR, image subtitle, and so on). |
| PLY-05 | M | Selection among multiple audio tracks. |
| PLY-06 | M | External and embedded text subtitles (SRT, WebVTT, ASS as plain text), delivered as WebVTT. |
| PLY-07 | C | Image-based subtitles (PGS, VobSub). Requires video transcoding. |
| PLY-08 | M | Every media request is authorized by a short-lived, revocable playback grant. |
| PLY-09 | M | Concurrent FFmpeg processes are limited and cleaned up when playback stops or goes idle. |
| PLY-10 | S | Subtitles can be searched for and downloaded from a free service with an official API, in the profile's subtitle language, from the player and the title pages, and are shown at once as WebVTT. Downloads never touch a media root (ADR-17). |
| CST-01 | M | Cast from supported browsers to Google TV with play, pause, seek, volume and stop. |
| CST-02 | M | Audio and subtitle track selection while casting. |
| CST-03 | M | Progress is saved while casting. |
| CST-04 | S | Progress keeps being saved if the sending device sleeps or closes. |

### 3.6 Administration

| ID | Pri | Requirement |
|---|---|---|
| ADM-01 | M | Manage libraries, accounts, profiles and settings. |
| ADM-02 | M | Review and correct unmatched or wrong matches. |
| ADM-03 | M | View background jobs and scan results; retry or cancel jobs. |
| ADM-04 | S | View active playback sessions and stop them. |
| ADM-05 | S | System health page: FFmpeg, FFprobe, GuessIt, TMDB, database, disk space, folder access. |

### 3.7 External media sources (optional)

Priority within this optional module; none of it is part of the MVP or 1.0. Design: [EXTERNAL-SOURCES](EXTERNAL-SOURCES.md).

| ID | Pri | Requirement |
|---|---|---|
| EXT-01 | M | The module is optional and disabled by default; disabled, it makes no requests and shows nothing. |
| EXT-02 | M | Discovery is provider independent and tries, in order: official API, WordPress REST API, RSS/Atom, JSON-LD and structured metadata, existing extraction rules, AI analysis of public HTML. |
| EXT-03 | M | AI produces declarative JSON extraction rules for movies, shows, seasons, episodes, publication dates, pagination and canonical URLs. AI output is never executed as code. |
| EXT-04 | M | Validated rules are stored in the database with version history and rollback, and reused without further AI requests. |
| EXT-05 | S | Structural changes are detected and AI-assisted rule regeneration is requested when needed. |
| EXT-06 | M | Configurable AI providers: OpenAI, Anthropic, Gemini, DeepSeek, Ollama and OpenAI-compatible APIs, with user-provided API keys. |
| EXT-07 | M | AI usage limits and cost tracking. |
| EXT-08 | M | Configurable scan intervals per source. |
| EXT-09 | M | Protection against SSRF and against prompt injection from external HTML. |
| EXT-10 | M | Source access restrictions are respected; nothing is circumvented. |
| EXT-11 | S | Profiles follow TV shows and see upcoming, newly published and missing episodes. |
| EXT-12 | S | Episode tracking uses each profile's own watch history. |
| EXT-13 | C | Automatic download and import, only from sources an administrator has authorized. |

## 4. Non-functional requirements

| ID | Requirement | Target (validate in the proof of concept) |
|---|---|---|
| NFR-01 | Runs on 16 GB RAM, low-powered CPU, no dedicated GPU. | Application idle footprint under 1 GB. |
| NFR-02 | Direct Play costs close to nothing. | Nginx serves the bytes; PHP only authorizes. |
| NFR-03 | Remux and audio transcode are viable. | Sustained speed at least 5× real time for 1080p. |
| NFR-04 | Fast browsing. | List and search pages under 300 ms server time with 20,000 files. |
| NFR-05 | Fast incremental scan. | A no-change scan of 20,000 files under 5 minutes on local disk. |
| NFR-06 | Privacy. | No telemetry or analytics. Outbound traffic limited to TMDB and, only when casting is enabled, Google's Cast SDK; the optional external sources module, when enabled, adds the configured sources and AI provider. |
| NFR-07 | No search engine indexing, no anonymous content. | Sign-in required for everything except the sign-in page and static assets. |
| NFR-08 | Internationalization ready. | All UI strings in language files; layout works right-to-left. |
| NFR-09 | Portability. | Same code and Nginx include in the development stack and the all-in-one image. |
| NFR-10 | Quality. | Automated tests for authorization, PIN, scanning safety, recognition mapping, playback decision and progress rules. |

## 5. Out of scope (for 1.0)

Content discovery or recommendations; downloading or acquiring media (except EXT-13 in the optional module); live TV and DVR; music and photos; DRM; multi-server federation; social features; native mobile or TV apps; subtitle downloading; OCR of image subtitles; HDR tone mapping.

## 6. Open questions and accepted defaults

The defaults below were accepted on 2026-12-04. Those about hardware, devices, library contents and the domain (Q-02 to Q-06) are working assumptions: replace them with real values during Phase 1. Q-02 is confirmed (2026-12-05): the owner has a domain for the server; the host name is configured on the server only.

| ID | Question | Proposed default | Affects |
|---|---|---|---|
| Q-01 | How is PMS reached: LAN only, VPN, or public internet? | LAN plus VPN. No open public exposure. | Security, TLS, Cast |
| Q-02 | Is there a domain whose DNS can be managed (needed for a publicly trusted certificate)? | Yes, with DNS-01 certificates. **Blocks Cast testing.** | Cast, deployment |
| Q-03 | Exact CPU model, OS, and does the CPU have an integrated GPU (for example Intel Quick Sync)? | Assume none usable. | Transcoding |
| Q-04 | Which playback devices matter: Google TV model(s), browsers, iPhone/iPad? | Chrome/Edge/Android plus one Google TV. iOS plays in Safari but cannot cast with the web sender. | Cast, player |
| Q-05 | Typical library: containers, video and audio codecs, 4K/HDR share, subtitle types, file count? | Mostly 1080p H.264/HEVC in MKV, SRT subtitles, under 20,000 files. | Streaming, NFRs |
| Q-06 | Where do media files live: local disks, USB, network share? | Local disks. | Scanning, performance |
| Q-07 | May audio-only transcoding be enabled by default? | Yes. It is cheap, and without it many DTS/AC-3 files have no sound in browsers. | PLY-02, PLY-03 |
| Q-08 | Account model: one household account with profiles, or one account per person? | Support several accounts, each owning profiles; most homes use one. | Data model, UI |
| Q-09 | Are parental controls needed in 1.0? | No (PRO-04 is later). | Data model |
| Q-10 | Which interface and metadata languages, and is right-to-left needed at launch? | Changed 2026-12-05: interface in English and Romanian, chosen per profile; RTL-safe layout. Metadata language is configured separately (MET-05). | i18n |
| Q-11 | Concurrent streams expected? | Up to 4 Direct Play, 2 remux, 1 video transcode. | Limits |
| Q-12 | Is the TMDB use strictly non-commercial and private? | Yes. | Licensing |
| Q-13 | Project license and repository visibility? | Decided 2026-12-04: public repository, MIT License. | Licensing |
| Q-14 | Backup expectations? | Nightly database dump plus configuration; media is out of scope. | Deployment |

### Questions for the optional external sources module

The defaults were accepted on 2026-12-04. This does not settle the facts behind them: the actual sources and their terms (Q-15) are still to be listed, and TMDB's position (Q-19) is still to be confirmed.

| ID | Question | Proposed default | Affects |
|---|---|---|---|
| Q-15 | Which sources is the module meant for, and does their terms of use allow automated access and, separately, AI processing? | Only sources that allow it, confirmed per source. | Legal, scope |
| Q-16 | May PMS write new files into a dedicated import folder, as the single exception to read-only media? | Yes, separate root, new files only. | LIB-10, security |
| Q-17 | May page structure be sent to cloud AI providers, or local models only? | Allowed per source; off until chosen. | Privacy |
| Q-18 | Monthly AI budget? | Zero until set. | EXT-07 |
| Q-19 | Do TMDB's terms permit an application that also contains an AI feature, given that no TMDB data reaches a model? | Confirm with TMDB before release. | Licensing |
| Q-20 | Should newly generated rules ever activate without approval? | Only regenerations, and only if enabled per source. | EXT-05 |

Answers recorded on 2026-12-07 (the owner asked for the safest option; the code already behaves this way). This is a project decision, not legal advice, and it does not settle the facts about any real source.

| ID | Answer | Go / no-go |
|---|---|---|
| Q-15 | No source is listed in the repository. The administrator adds a source only after reading its terms and confirms this when adding it (recorded with the account and time). Without a source's permission for automated access, it is not added. | Go: the module ships switched off and reads nothing until a source is added. | **Changed 2026-12-09 (owner):** the confirmation checkbox is gone; adding a source records who and when, the administrator answers for its terms.
| Q-16 | Yes: one separate import root, new files only. | Go. |
| Q-17 | Local models first. A cloud provider is used only when the administrator added it and allowed AI for that source; no page content leaves the server otherwise. | Go for local models; cloud AI stays off until Q-19 is confirmed. |
| Q-18 | Zero by default. The administrator sets a budget and limits on the AI tab. | Go. |
| Q-19 | Not confirmed. TMDB has to answer in writing before any release that includes the AI feature. | No-go for releasing cloud AI until confirmed; the rest can ship. |
| Q-20 | Automatic activation only for regenerations, only when enabled for that source, and only for rules that pass every check. A first set of rules always waits for the administrator. | Go. |

