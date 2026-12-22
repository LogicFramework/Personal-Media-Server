# Requirements

Status: **Approved on 2026-12-04**. Priority: `M` = must (MVP), `S` = should (1.0), `C` = could (later).

## 1. Purpose

Personal Media Server (PMS) is a lightweight, self-hosted application for organizing and streaming a personal movie and TV show collection. Priorities, in order: privacy, simplicity, usability, low resource consumption.

## 2. Actors

| Actor | Description |
|---|---|
| Administrator | Account holder who manages libraries, accounts, jobs and settings. |
| Member | A person admitted by an administrator's invitation, who proves their email address with a code at each sign-in. |
| Identity | The one personal identity of an account (name, avatar, preferences). Owns the viewing data. There are no profiles to create, choose or protect with a PIN (contract revision 2). |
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
| LIB-10 | M | Original media files and folders are never modified, renamed, moved or deleted. |
| LIB-11 | M | A library belongs to an account and is managed from the web interface; only people with a grant see it. Libraries created on the command line belong to the server and only administrators see them. |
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
| REC-08 | S | NFO files left by Kodi, Jellyfin, Emby, tinyMediaManager, Radarr or Sonarr are read, never written: a TMDB, IMDb or TVDB id in them names the record without a search, their title and year are searched for instead of the file name (not a title that reads like a release name, such as `Show S01 720p WEB-DL`, in an NFO without any id: media managers write those for folders they could not identify), an episode NFO's numbers replace those of the file name, and without TMDB they give the title, year, plot and content rating shown (the rating also where TMDB has none of a known age, PRO-05). Corrections (REC-07) come first; reading them can be turned off. *Built 2026-12-21.* |
| MET-01 | M | TMDB provides titles, overviews, genres, posters, backdrops, cast, episode information and the collections movies belong to. |
| MET-02 | M | Images are downloaded and served by PMS; browsers never request them from TMDB. |
| MET-03 | M | TMDB attribution (logo and notice) is shown on an About page. |
| MET-04 | M | Cached TMDB content is refreshed or purged before it is six months old. |
| MET-05 | S | The metadata language is configurable. |
| MET-06 | M | The catalog and playback keep working when TMDB is unreachable. |

### 3.3 Accounts, admission and viewing data

| ID | Pri | Requirement |
|---|---|---|
| ACC-01 | M | After the first administrator, people join only by an administrator's invitation (email or shareable link) and prove their email address with a six-digit code. Members sign in with email codes only; administrators may use a password or a code. There is no public sign-up (contract revision 2; see `docs/mobile-contract-v2.md`). |
| ACC-02 | M | The first administrator is created from the command line, or in the browser at `/setup` with a one-time setup code that only the server operator can read (decided 2026-12-09). |
| ACC-03 | S | Two-factor sign-in for administrators: an authenticator app (TOTP, RFC 6238) turned on from the account page with a code and the password, 10 single-use recovery codes; then every sign-in that ends in a session or a token (password, email code, apps, revision 1 device tokens, host recovery) asks for a code, also through the API for the Android app. Turned off by the account, by another administrator or with `pms:2fa:disable` on the server (built 2026-12-21). |
| PRO-01 | — | ~~Multiple profiles with a name, avatar and optional PIN.~~ **Replaced in contract revision 2:** exactly one identity per account, no profile selection or PIN. |
| PRO-02 | — | ~~PIN entry is rate limited.~~ **Dropped with the PIN.** Login codes are rate limited per recipient, address and transaction instead. |
| PRO-03 | S | Per-account preferences: interface language, audio language, subtitle language and mode, list/grid view. |
| PRO-04 | M | Access is granted by scope: all libraries (including future ones) or any combination of libraries, movies, series and collections; grants merge, deny by default, with per-member limits (streams, devices, quality, transcoding, downloads, expiry, suspension). |
| PRO-05 | S | Age ratings: each movie and show keeps its content rating from TMDB (one country, `metadata.ratingCountry`, otherwise the United States) or, where TMDB has none, from its NFO file (REC-08), as a label and a minimum age, shown as a badge and correctable by hand. A member may get a highest age (0, 6, 7, 10, 12, 13, 14, 15, 16 or 18) and may be kept from titles without a rating; a title above it does not exist for the member anywhere, playback and API included, and episodes follow their show. Administrators are never limited (built 2026-12-21). |
| ACT-01 | M | Each account has its own playback progress and watch history. |
| ACT-02 | — | ~~Each profile has favorites and a watchlist.~~ **Dropped on 2026-12-09 (owner):** the *My List* page and the favorite and watchlist buttons are gone. The viewing history stays, at `/history`. The API endpoints and tables of the two lists are unused and are kept until removed on request. Lists of one's own (ACT-08) came later instead. |
| ACT-03 | M | Titles show as *unwatched*, *partially watched* or *watched*; shows and seasons aggregate episode state. |
| ACT-04 | M | Continue watching lists partially watched titles and the next episode of shows in progress. |
| ACT-05 | M | At the end of an episode the next one is offered, with optional autoplay. |
| ACT-06 | M | Watched state can be set or cleared manually for an episode, season, show or movie. |
| ACT-07 | S | Notifications: a bell in the header lists new movies and episodes the account may watch and, for administrators, a newer version of the server, with each account's read state (built 2026-12-21). |
| ACT-08 | S | Lists of one's own, shared read-only with chosen accounts (built 2026-12-19). |
| ACT-09 | S | Viewing statistics: a year in numbers for each person; administrators see everyone's (built 2026-12-19). |
| ACT-10 | S | Requests: members ask for a title they cannot find; an administrator marks it done or declined (built 2026-12-17). |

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
| BRW-09 | S | Person pages with photographs, *More like this* from TMDB's recommendations limited to titles on the server, and titles in the reader's language (built 2026-12-18). |
| BRW-10 | S | *Calendar*: the episodes airing in the next 30 days of the shows the account has started, or of all shows (built 2026-12-18). |

### 3.5 Playback

| ID | Pri | Requirement |
|---|---|---|
| PLY-01 | M | Responsive web video player with seek, volume, fullscreen, keyboard and touch controls. |
| PLY-02 | M | Playback mode order: Direct Play, remux, audio-only transcode, video transcode. |
| PLY-03 | M | Video transcoding is disabled by default and requires explicit administrator opt-in. |
| PLY-04 | M | When a file cannot be played, the reason is shown (codec, HDR, image subtitle, and so on). |
| PLY-05 | M | Selection among multiple audio tracks. |
| PLY-06 | M | External and embedded text subtitles (SRT, WebVTT, ASS as plain text), delivered as WebVTT. ASS as plain text is now the fallback where PLY-16 cannot draw it. |
| PLY-07 | C | Image-based subtitles (PGS, VobSub). Requires video transcoding. |
| PLY-08 | M | Every media request is authorized by a short-lived, revocable playback grant. |
| PLY-09 | M | Concurrent FFmpeg processes are limited and cleaned up when playback stops or goes idle. |
| PLY-10 | S | Subtitles can be searched for and downloaded from a free service with an official API, in the profile's subtitle language, from the player and the title pages, and are shown at once as WebVTT. Downloads never touch a media root (ADR-17). |
| PLY-11 | S | *Skip intro* and *Skip credits*: the worker finds the opening and closing a season's episodes share from audio fingerprints, reading the files only (built 2026-12-18). |
| PLY-12 | S | Pictures on the seek bar (built 2026-12-18). |
| PLY-13 | S | *Watch together*: people allowed to watch the same title are kept at the same place; each watches their own stream (built 2026-12-18). |
| PLY-14 | S | A phone as the remote of the account's open web players (built 2026-12-18). |
| PLY-15 | C | Night mode for sound: loudness evened out in the browser (built 2026-12-18). |
| PLY-16 | S | ASS/SSA subtitles drawn with their fonts, colours, positions and effects in the web player (libass in WebAssembly), WebVTT text where the browser cannot, in picture-in-picture and on Cast; *Styled subtitles* switch per browser (built 2026-12-21). |
| CST-01 | M | Cast from supported browsers to Google TV with play, pause, seek, volume and stop. |
| CST-02 | M | Audio and subtitle track selection while casting. |
| CST-03 | M | Progress is saved while casting. |
| CST-04 | S | Progress keeps being saved if the sending device sleeps or closes. |

### 3.6 Administration

| ID | Pri | Requirement |
|---|---|---|
| ADM-01 | M | Manage libraries, members, invitations, grants, limits, mail, CAPTCHA and settings. |
| ADM-02 | M | Review and correct unmatched or wrong matches. |
| ADM-03 | M | View background jobs and scan results; retry or cancel jobs. |
| ADM-04 | S | View active playback sessions and stop them. |
| ADM-05 | S | System health page: FFmpeg, FFprobe, GuessIt, TMDB, database, disk space, folder access. |
| ADM-06 | S | *Missing episodes* page: per show in an enabled library, the episodes TMDB says have aired that have no present file, and the next one to air. TMDB is asked once a day for shows with something airing or undated, once a month for the others. Read-only: nothing is downloaded and nothing is written to a media root. |
| ADM-07 | S | Library report and *Disk space* page: what takes the most room, unreadable and duplicate files; read-only (built 2026-12-17 and 2026-12-18). |
| ADM-08 | S | Scan trigger for Sonarr, Radarr and scripts: one integration key (shown once, stored as a hash, password asked again to make or revoke it) lets `POST /api/v1/integrations/scan` queue an incremental scan of the library holding the imported file, or of every library of the sender's kind when the path is not one of the server's (built 2026-12-21). |
| ADM-09 | S | Outgoing notifications: up to 10 ntfy topics or webhooks (JSON, optionally signed with HMAC-SHA256), each with the news it wants: new movies and episodes (the movies of a run in one message, the episodes of a show and day in one), new title requests, a newer version; *Send a test*. Sent only by the worker, with the queue's retries and short timeouts; addresses and secrets stored encrypted; messages name titles, never who watched or asked (built 2026-12-21). |
| ADM-10 | S | Import watch history from Jellyfin, Emby or Plex: server address and API key or token (password asked again), the source's users mapped to accounts or skipped, a preview with counts and the titles not found, then the import. Matched by TMDB, IMDb or TVDB numbers already stored, episodes by show, season and number; only titles the account may see; watched becomes watched, a position is set only where nothing newer is here, nothing is lowered, running it twice changes nothing; the 60 s and 90 % rules apply. Read only by the worker; the key is kept encrypted only for the run (built 2026-12-21). |

### 3.8 Likes and discovery (asked by the owner on 2026-12-21)

| ID | Pri | Requirement |
|---|---|---|
| DSC-01 | S | Each account can like or dislike a movie, a show and a person; the mark is kept by TMDB's id, so it outlives the expiry of TMDB's data and the deletion of a library. These are not the dropped favorites (ACT-02). |
| DSC-02 | S | Suggestions of movies and shows that are **not** on the server, built from what the account watched and marked (common people, genres, TMDB's recommendations and rating, missing parts of collections), each with the reason it is suggested: one row at the end of Home and the page *Discover*. A member with an age limit (PRO-05) gets only titles whose rating TMDB was asked for and the limit allows. |
| DSC-03 | S | Every suggestion can be hidden for good, or marked as seen and liked or not, which teaches the suggestions; every mark can be undone. |
| DSC-04 | S | *Want it* puts a suggestion on the account's wanted list, which empties itself as titles arrive; the administrator sees what members want and how many, never who. |

### 3.7 External media sources

The external sources module was built in Phase 9 and **removed on 2026-12-09 at the owner's decision** (code, tables, documents and requirements EXT-01 to EXT-13). It is in the git history if it is wanted again.

## 4. Non-functional requirements

| ID | Requirement | Target (validate in the proof of concept) |
|---|---|---|
| NFR-01 | Runs on 16 GB RAM, low-powered CPU, no dedicated GPU. | Application idle footprint under 1 GB. |
| NFR-02 | Direct Play costs close to nothing. | Nginx serves the bytes; PHP only authorizes. |
| NFR-03 | Remux and audio transcode are viable. | Sustained speed at least 5× real time for 1080p. |
| NFR-04 | Fast browsing. | List and search pages under 300 ms server time with 20,000 files. |
| NFR-05 | Fast incremental scan. | A no-change scan of 20,000 files under 5 minutes on local disk. |
| NFR-06 | Privacy. | No telemetry or analytics. Outbound traffic limited to TMDB and, only when casting is enabled, Google's Cast SDK; and, only when an administrator adds one, to their ntfy servers and webhook addresses (titles and links, never who watched; ADM-09); and, only while an administrator imports watch history, to the Jellyfin, Emby or Plex server they typed (ADM-10). |
| NFR-07 | No search engine indexing, no anonymous content. | Sign-in required for everything except the sign-in page, first-run setup (closed once an account exists), static assets, the health ping, the bearer addresses (playback grants and [signed picture addresses](API.md#signed-picture-addresses)) and the anonymous API routes of [API](API.md): browser sign-in, server identification, device sign-in and pairing, the scan trigger (its own [integration key](SECURITY.md#integration-key), ADM-08), and CORS preflights. |
| NFR-08 | Internationalization ready. | All UI strings in language files; layout works right-to-left. |
| NFR-09 | Portability. | Same code and Nginx include in the development stack and the all-in-one image. |
| NFR-10 | Quality. | Automated tests for authorization, admission and login codes, scanning safety, recognition mapping, playback decision and progress rules. |

## 5. Out of scope (for 1.0)

Recommendations among the titles on the server beyond TMDB's *More like this*; downloading or acquiring media (*Discover* only names titles, DSC-02); live TV and DVR; music and photos; DRM; multi-server federation; social features; native mobile or TV apps (the server's API serves them, see ARCHITECTURE ADR-20: devices exist since 2026-12-10, catalog and administration endpoints since 2026-12-11; the apps themselves stay out of scope); OCR of image subtitles; HDR tone mapping. Subtitle downloading, once listed here, was built as PLY-10.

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
| Q-09 | Are parental controls needed in 1.0? | No (PRO-04 is later). Since 2026-12-21 a member can have a highest age rating (PRO-05); there are still no time limits or schedules. | Data model |
| Q-10 | Which interface and metadata languages, and is right-to-left needed at launch? | Changed 2026-12-05: interface in English and Romanian, chosen per profile; RTL-safe layout. Metadata language is configured separately (MET-05). | i18n |
| Q-11 | Concurrent streams expected? | Up to 4 Direct Play, 2 remux, 1 video transcode. | Limits |
| Q-12 | Is the TMDB use strictly non-commercial and private? | Yes. | Licensing |
| Q-13 | Project license and repository visibility? | Decided 2026-12-04: public repository, MIT License. | Licensing |
| Q-14 | Backup expectations? | Nightly database dump plus configuration; media is out of scope. | Deployment |

