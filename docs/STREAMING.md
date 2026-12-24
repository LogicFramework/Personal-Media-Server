# Streaming, remuxing, transcoding and Google Cast

Statements marked **(validate)** are assumptions that the proof of concept must confirm.

## 1. Principles

1. Direct Play first. Then remux, then audio-only transcode, and video transcode only if enabled.
2. Never write to media folders. Derived files go to the cache directory.
3. Nginx moves bytes; PHP only decides and authorizes.
4. Every FFmpeg process is owned, limited and cleaned up by the stream supervisor.

## 2. Playback modes

| Mode | Used when | CPU | Delivery |
|---|---|---|---|
| Direct Play | Container, video, selected audio all supported; default audio track (or the client can switch) | negligible | Original file, byte ranges |
| Remux | Codecs supported, container or audio selection is not | low, I/O bound | HLS fMP4, `-c copy` (copied AAC also passes `aac_adtstoasc`, needed for MPEG-TS sources) |
| Audio transcode | Video supported, audio not | low–moderate | HLS fMP4, `-c:v copy -c:a aac` |
| Video transcode | Video codec, profile, level or resolution unsupported, or image subtitle burn-in | very high | HLS fMP4, H.264 + AAC, **disabled by default** (§8) |
| Unplayable | Required mode is not allowed | — | Clear reason to the user |

## 3. Decision engine

A pure, unit-tested function: `(media streams, client capability profile, requested tracks, server policy) → (mode, tracks, reasons)`.

- Browser capabilities are detected with `canPlayType`, `MediaSource.isTypeSupported` and `navigator.mediaCapabilities`.
- Cast capabilities come from a server-side device profile selected by the administrator (the API also accepts one per request). A custom receiver can refine it with `canDisplayType()`.
- HDR content goes only to clients that declare HDR. No tone mapping, so HDR video is never re-encoded: if it would have to be, the file is unplayable even with video transcoding enabled. Dolby Vision is not distinguished from other HDR formats. **(validate)**
- 10-bit H.264 and unusual profiles are treated as unsupported unless declared. A codec declared without a profile covers H.264 up to High, HEVC Main, VP9 Profile 0 and AV1 Main; a declared H.264 High or Main, or HEVC Main10, also covers the profiles below it. A declared level limit is not met by a stream of unknown level.
- Without a requested track, the audio stream flagged default (otherwise the first) is used; no subtitle is chosen. Resolving a profile's language preferences is the caller's job.
- Text subtitles never change the mode.
- HLS fMP4 copies only H.264, HEVC, VP9 and AV1 video and AAC, MP3, AC-3, E-AC-3, Opus and FLAC audio. Anything else that cannot be played directly is transcoded. **(validate, T1.5)**
- Audio transcoding produces AAC and needs a client that declares it. Video transcoding produces H.264 with AAC audio (also when the source audio could be copied), no taller than the server ceiling, the client limit or the source; a source wider than 2560 or taller than 1440 counts as 4K.
- Missing files and stream limits are checked outside the engine.

Implementation: `modules/Playback/Services/Decision/`. The reason and error codes are listed in [API](API.md#reason-and-error-codes).

### Cast reference profile (from Google's supported media page, checked 2026-12-04)

| | Chromecast with Google TV | Google TV Streamer |
|---|---|---|
| H.264 High | up to level 5.1, 4K30 | up to 5.2, 4K60 |
| HEVC Main/Main10 | up to 5.1, 4K60 (not in MPEG-TS) | same |
| VP9 Profile 2 | yes | yes |
| AV1 Main | not listed | up to 5.1 |
| Containers | MP4, WebM, MP2T, MP3, OGG, WAV — **MKV and AVI not listed** | same |
| Audio | AAC, MP3, Opus, Vorbis, FLAC, WAV; AC-3/E-AC-3 by passthrough, runtime check | same |
| Text subtitles | WebVTT, TTML, CEA-608/708; CORS required; no SRT/ASS | same |

The server-side profiles follow this table, with these choices:

- The page lists containers once for all devices, and its audio codec list names only audio devices; both are assumed to hold for these two. **(validate, T1.7)**
- Only the listed video profiles are declared, so VP9 Profile 0 and VP8 are not. **(validate, T1.7)**
- AC-3 and E-AC-3 are left out until a runtime check confirms passthrough, and HDR because it depends on the display.
- Transcoded audio is stereo, and audio track switching is off (§6). **(validate)**

## 4. Playback authorization

1. The signed-in account calls `POST /api/v1/playback` with a scanned `media_files` id.
2. PMS checks that the account may play the file, decides the mode from the stored probe results (§3), and creates a `playback_sessions` row and a 256-bit random token; only its hash is stored.
3. Media URLs are `/stream/{token}/…`. One grant covers one account, one media file and its subtitles and segments.
4. Each request: hash lookup, expiry, revocation, then the whole permission again (below) → `X-Accel-Redirect` to an `internal` Nginx location. For a Cast device the grant also opens the title's poster and the subtitles moved by an offset (§9); nothing else is reachable without a sign-in.
5. Lifetime: sliding 4 hours of inactivity, 24 hours absolute. Revoked on stop, sign-out, password change, suspension, end of access, revocation of the grant that allowed the file, or by an administrator (until the administration pages exist: `poc:revoke <id>`).

### Permission, checked at creation and on every request

- The account exists and is not banned; the account is active (not suspended, its access end date not passed) and a grant still allows the file; the password is unchanged since the grant was made (a fingerprint of the hash is stored). A member's limits (simultaneous streams, highest quality, transcoding) are applied when the session is created; sessions of one account for the same file count once, so a retry or a seek costs no slot, and an abandoned session frees its slot after the idle window.
- The file's library is visible to the account ([SECURITY, Libraries](SECURITY.md#libraries)), or every movie and show the file plays is given by the account's grants of single movies, series and collections (PRO-04; an episode counts as its show, a collection grant covers its movies), exactly as `Catalog` decides what the account sees; the library is **enabled**: owners and administrators still see a disabled library, but nothing plays from it. `PlayableFiles` asks `Catalog` through `FileGate` only when the library itself is not visible: four indexed queries more (the account's grants of single titles, the movies and shows the file plays, the grants among those, the library).
- A library of an account that is not an administrator: the owner still has the folder, both as stored and with links resolved. This applies to everyone who plays from it.
- The file is not marked missing, still has the path the grant was made for, and resolves inside its media root.

### When access is lost

| Change | Effect on existing grants |
|---|---|
| Library unshared, or deleted by its owner | Next request: refused and revoked |
| Grant of the movie, series or collection taken back or expired | Next request: refused and revoked |
| Library disabled | Next request: refused and revoked |
| Folder taken away from the owner (this also disables the library) | Next request: refused and revoked, also if the library is later enabled again without the folder |
| Account banned or suspended; password changed; access ended | Next request: refused and revoked |
| App or television removed, or signed out | Its grants are revoked at once; those of other devices and browsers keep playing |
| Sign-out in a browser, including session timeout | Grants started from that browser are revoked at once; those of other browsers and devices keep playing |
| Profile, account or catalog entry deleted | The session row is deleted with it |
| File missing, moved, or its disk unavailable | Refused, not revoked: it works again if the same path returns before the grant expires. Its owner can still read and stop the session; seek answers `file_missing`. A moved file needs a new session |

A revoked grant never becomes valid again, for example by sharing the library once more. Nothing watches for these changes: a grant that makes no further request simply expires, and FFmpeg for it stops after 90 s without an accepted request, or at once when the refused request revokes it. A session that was waiting to start when access was lost can still be started by the supervisor; its files cannot be fetched.

Grants are not bound to an IP address, because the Cast device differs from the sender. Redirect paths are built only from database records, re-checked against the media root on every request, and URL-encoded.

Streaming requests need no sign-in; they carry the grant's token only. The `/api/v1/playback` endpoints need a signed-in account.

`poc:grant` (command line only) still creates trial grants bound to a path, without account or file id; the checks above do not apply to them, and they have no subtitles.

Implementation notes (from T1.4):

- Tokens look like `pmsg_` plus 43 characters. The fixed prefix lets logs be redacted reliably.
- Nginx drops most upstream headers on `X-Accel-Redirect`, so CORS headers for files are set in `deploy/nginx/pms-internal.conf`, which also includes the security headers.
- **Limitation:** revocation and expiry stop new requests only. A response already being sent continues to its end. A player that requests the whole file in one open range can therefore keep receiving it after revocation. Capping response length is an open option.

## 5. HLS pipeline (remux and transcode)

- The supervisor runs FFmpeg with an argument array (no shell), writing init and media segments to `<cache>/hls/{session}/{generation}/`.
- fMP4 segments, target 6 s. With `-c copy`, segments can only cut on keyframes, so real durations vary.
- Playlist type `EVENT`; it becomes complete when FFmpeg finishes.
- Seeking inside the produced range is local. Beyond it, FFmpeg restarts at the last keyframe before the target (found with FFprobe), the generation number rises and `actual_offset_ms` records where the new run begins. The player must add that offset to show and report **source** time; it reads it from the status request before attaching the run.
- A restart passes `-noaccurate_seek -ss <keyframe + 140 ms>`. For containers such as Matroska with B-frames FFmpeg seeks 3/23 s (130 ms) before the given time; with the earlier 1 ms margin such runs began one whole keyframe interval before `actual_offset_ms`. Without `-noaccurate_seek`, transcoded audio started later than the copied video. A file with another keyframe less than 140 ms after the chosen one may start at that one (MP4) **(validate)**; the margin must be rechecked with the server's FFmpeg version **(validate, T1.10)**.
- The picture at `actual_offset_ms` does not sit at playlist time 0 but at the run's first video timestamp, 83–126 ms in the test media (B-frame delay and audio that starts slightly earlier). Source time is therefore `actual_offset_ms + playlist time − that start`. The server does not record the start; the web player takes it from hls.js, which reports the first video timestamp of the first segment (0.083 s in the test media), also for runs from the beginning of a file. With native HLS it only has the start of the buffered range **(validate)**.
- Native HLS in Chromium plays a growing playlist as a live stream with no seekable range (see P2 results), so the web player uses hls.js (vendored in `public/assets/vendor/hls.js/`, started with `startPosition: 0`) while FFmpeg is still producing. A seek beyond the produced range stops at its end, so the player must request a restart itself. Right after a start the playlist may hold only one segment.
- Read rate is throttled after an initial burst so a stream does not copy an entire large file needlessly.
- A running FFmpeg with no request for 90 s is stopped and its files removed; the next request restarts it. Files of a finished run are kept for 30 minutes after the last request. A progress report counts as a request unless it says `paused` ([API](API.md#progress-reports)), so a paused player's stream stops like any idle one. A separate, longer grace period for paused players does not exist.
- Limits (defaults): 2 streams that need FFmpeg (`pms.maxStreams`), of which at most 1 converts video (`pms.maxVideoTranscodes`); a waiting conversion does not hold up a remux. Cache cap 20 GB. `pms.videoThreads` caps the threads of a conversion (0, the default, leaves it to FFmpeg).
- When the cache cap is reached, files of finished streams that had no request for 90 s are removed, longest unused first; if that is not enough, nothing new starts. Running streams keep every segment and can exceed the cap: at a hard limit (default 25 GiB) the largest running stream is stopped and marked failed. Neither limit measures free disk space.
- A running FFmpeg whose files do not change in size for 120 s is stopped and marked failed.
- Revocation, expiry, a seek or a deleted session stops the process; a grant revoked while the file is being probed starts none. A process that cannot be killed (stuck in uninterruptible I/O) keeps its slot until it ends.
- Exactly one supervisor runs per cache: it holds a lock on `<cache>/stream-supervisor.lock`, and a second one exits with an error.
- On SIGTERM, SIGINT, SIGQUIT or SIGHUP, and on an unexpected error, every FFmpeg is stopped before the database is touched. If the database stays unavailable for 90 s, all streams are stopped.
- **Killed supervisor:** FFmpeg is started through util-linux `setpriv --pdeathsig KILL`, so the kernel kills it when the supervisor dies (`pms.setprivPath`; without a working `setpriv` a warning is logged). At start the supervisor also searches the process table for FFmpeg writing into its cache, whether or not it was recorded, kills it and clears the cache. This needs Linux, the `posix` extension and a supervisor running as the user that started those processes.
- Sessions of rows that no longer exist lose their files. The supervisor polls every 500 ms; `LISTEN/NOTIFY` is not used yet.

Alternatives to compare in the PoC: a playlist precomputed from a keyframe index with on-demand segments; remuxing to a cached MP4 and Direct Playing it.

## 6. Audio tracks

- Direct Play: browsers generally cannot switch audio tracks in progressive files, so choosing a non-default track in a browser uses remux.
- Remux/transcode: one selected audio track is mapped; switching restarts at the current position. Alternate HLS audio renditions are a later improvement.
- Cast: whether the receiver can switch tracks in progressive MP4 is not documented on the pages checked. **(validate)**
- Multichannel to AAC: keep up to 5.1 where the client declares at least six channels, otherwise downmix to stereo. The session records the limit and the supervisor passes it to FFmpeg.

## 7. Subtitles

| Input | Handling |
|---|---|
| External SRT, VTT | Detect encoding, convert to UTF-8 WebVTT in cache |
| External ASS/SSA | Convert to WebVTT, and keep the script as UTF-8 ASS for styled rendering in the web player (below) |
| Embedded text | Extract to WebVTT in a background job (reads the whole file); cache. An ASS/SSA track is kept as UTF-8 ASS too |
| Image (PGS, VobSub, DVB) | Drawn into the video when video transcoding is on (§8); otherwise listed but unsupported |

- External files are matched by base name with optional language, `forced` and `sdh` suffixes, in the same folder or a `Subs` folder.
- Recognized files: SRT, VTT, ASS, SSA; SUP and IDX+SUB (image). A lone `.sub` is ignored.
- A subtitle belongs to the video with the longest matching base name. In a `Subs` folder, `Subs/<video name>/*` also matches, and names made only of tags (`2_English.srt`) match when the folder above holds one video.
- `forced` or `foreign` mark forced; `sdh`, `cc` or `hearing impaired` mark SDH. `hi` means Hindi alone and SDH next to another language. Region tags (`pt-BR`) keep only the language.
- Delivery: `/stream/{token}/subtitles/{id}.vtt` serves the cached WebVTT in **source time**. PHP-FPM only queues a `convert_subtitle` job (when the subtitle is chosen at creation, or first requested) and answers `503` with `Retry-After` until a worker has converted it; a failed conversion answers `404` and is tried again when a new session chooses that subtitle. A source changed on disk is picked up at that moment too.
- When an HLS run starts at an offset, the player moves cues earlier by `actual_offset_ms` (status request) and drops cues that end before the run, as `SubtitleMarkup::shiftWebVtt` does (trial: `poc:subtitle … --offset <ms>`). Shifting by the offset alone left cues 83–104 ms early (see P4 below), so the web player also adds the run's first video timestamp (§5). For Cast the server moves them (§9) **(validate, T1.7)**.
- The web player supports a manual delay adjustment, in steps of 0.25 s, kept until the page is left.

**Styled ASS/SSA (PLY-16, 2026-12-21).** The web player draws ASS and SSA subtitles with their fonts, colours, positions and effects through JASSUB (libass in WebAssembly, vendored: ARCHITECTURE §5, `public/assets/vendor/jassub/NOTICE.md`).

- The same `convert_subtitle` job that writes the WebVTT also writes, for an ASS/SSA source, the script itself decoded to UTF-8 beside it in the cache (`<hash>.ass`; drawings and styles kept). An embedded track is extracted with `-c:s copy` to the `ass` muxer, which writes the header and styles of the track back. FFmpeg runs only in the worker, from an argument array; nothing is written under a media root. A cache entry from before (WebVTT without the ASS) is converted again on the next request for the ASS.
- Delivery: `/stream/{token}/subtitles/{id}.ass`, `text/x-ssa; charset=utf-8`, through the same grant check as the WebVTT (the grant's own file, an ASS/SSA subtitle only; `503` with `Retry-After` while a worker converts it). Always in **source time**: `offset_ms` is refused. Larger than 20 MiB: `404`. The session lists it as `styled_url` (API).
- Player: for a subtitle with `styled_url`, where the browser has WebAssembly, module workers, `OffscreenCanvas` and `requestVideoFrameCallback` and *Styled subtitles* is on, the player imports JASSUB (only then: no cost for other playback) and it draws on a canvas laid over the video, rendering at `mediaTime − (cue shift + delay)`, so HLS runs and the delay adjustment use the same times as the WebVTT cues above. Frames come from `requestVideoFrameCallback`, so seeking, pauses and speed changes follow the picture; the canvas sits in the stage and goes along into fullscreen and TV mode. Otherwise, and whenever JASSUB fails to start, the WebVTT track is shown as before. Choosing another subtitle, turning subtitles off, a new stream run and casting end the renderer and its worker. Picture-in-picture shows the WebVTT track (the window has the video without the canvas) and the styled one returns after. A television always gets WebVTT: Cast receivers do not run JASSUB.
- Fonts: every font a script names is drawn with JASSUB's default, Liberation Sans. Font queries are off (`queryFonts: false`): no Local Font Access permission prompt, no Google Fonts. Fonts attached to MKV files are not used yet (T12.12).
- Without cross-origin isolation (COOP/COEP, which this server does not send), JASSUB renders on one thread. It still creates its WebAssembly memory as shared; that this works in Firefox and Safari without isolation is **(validate, T12.13)**.
- Content-Security-Policy: `'wasm-unsafe-eval'` on the player page and on the static files under `/assets/vendor/jassub/` only (SECURITY).

Conversion rules (from T1.6, `modules/Playback/Services/Subtitle*`):

- Encoding order: explicit choice, byte order mark, BOM-less UTF-16, valid UTF-8, then the Windows code page of the language (from the file name or stream tag). Without a language only text that looks Western European is converted (as Windows-1252); anything else is refused rather than shown as garbage. UTF-8 with a few damaged bytes is refused too.
- **Limitation:** a single-byte code page accepts almost any bytes, so a wrong language gives wrong characters without an error. This also applies to Big5 files tagged only `zh`/`chi` (read as GB18030). The user needs a way to choose the encoding.
- PHP decodes to UTF-8 first (`iconv`), because FFmpeg 7.1 dropped cues from UTF-16 and wrong-code-page input and still exited successfully. Output without any cue is an error.
- FFmpeg's WebVTT output is then repaired: cue text is escaped, only `<b>`, `<i>` and `<u>` stay, and empty lines inside a cue and cues without text are removed. ASS drawing commands are removed before conversion; all styling and positioning is lost in the WebVTT (the styled path above keeps them).
- Embedded text codecs: SubRip, ASS/SSA, WebVTT, `mov_text`, in Matroska/WebM and MP4/MOV. Other containers and image subtitles are refused.
- The demuxer is forced from the extension and FFmpeg may only use the `file` protocol. Cache names are hashes of source path, size, modification time and options; files are written under a temporary name and renamed. A cache folder that overlaps a media root is refused.
- Trial: `php spark poc:subtitle <file> [--stream <index>] [--language <code>] [--encoding <name>]`; a video without `--stream` lists its subtitle streams.

### P4 results — conversion only, development machine (2026-12-04)

Docker Desktop on Windows (16 threads), FFmpeg 7.1.5, generated samples. **P4 is not passed yet:** it still has to run on the target server. Synchronization after seeking was checked later, see below.

| Check | Result |
|---|---|
| External SRT in the Windows code pages for Arabic, Persian, Cyrillic, Greek, Hebrew, Thai, Japanese, Korean, both Chinese, Central European, Turkish and Western text | Decoded exactly (automated tests) |
| UTF-8, UTF-16 with and without mark, UTF-32 with mark | Decoded exactly |
| External ASS/SSA and VTT; embedded SubRip, ASS, WebVTT and `mov_text` | Converted to WebVTT |
| Converted Arabic, Cyrillic, CJK, Hebrew, Thai and ASS samples parsed by a `<track>` element in the built-in Chromium browser | Cues, times and characters as expected. Not checked on screen during playback, in other browsers or on Cast |
| Cue times in an MKV whose timestamps start at 10 s | Shifted to start from zero. The seek check below used files that start at −0.021 s and 0; a large start time was not checked with seeking **(validate)** |

Extraction of one embedded track with `poc:subtitle`, 2 h of generated 1080p H.264 with 5.1 AC-3, 1500 cues (375 in the small file), file on the container's own disk. "Cold" means the file was first dropped from the page cache (`dd iflag=nocache`); the Windows host may still cache the virtual disk.

| File | Cold, 3 runs per track | Plain `cat` of the file, cold | Warm | Cached result |
|---|---|---|---|---|
| 2.1 GB (30 min) | 4.1–4.2 s (SubRip and ASS) | 3.8–3.9 s | 0.5–0.6 s | 3 ms |
| 8.2 GB (2 h) | 16.5–17.7 s (SubRip and ASS) | 15.2–15.8 s | 2.8–18.2 s (unstable) | 11 ms |

- Cold extraction costs about as much as reading the file once (about 2 s per GB here). A slower disk or a network share will take proportionally longer; a 50 GB file at 150 MB/s would need more than five minutes **(validate)**.
- Both tracks of the large file in a single FFmpeg pass took 16.1 s (one run), so a job should extract all text tracks of a file at once. The current class extracts one track per call.
- Extraction must therefore stay a background job, ideally run before first playback. The 30-minute time limit is a starting value.
- Not measured: a file on a Windows bind mount, a real movie, memory use.

### P4 results — synchronization after seek in browser playback, development machine (2026-12-05)

Docker Desktop on Windows, FFmpeg 7.1.5, [synthetic samples](TEST-MEDIA.md) (1080p H.264 with B-frames, 30 s, burned-in clock). Built-in Chromium 156 with hls.js 1.7.4; the shifted WebVTT was attached to the video as a text track by a test script, because there is no player or subtitle endpoint yet. Picture and cue were compared in paused screenshots. **P4 is not passed yet:** target server and real files are still needed.

| Case (restart requested at) | Run begins (`actual_offset_ms`) | Result |
|---|---|---|
| `08` MKV, remux, embedded SubRip (15 s) | 14035 | The expected cue is shown; cue 4, already running, starts with the run. Cues 5 and 6 appeared and disappeared on time during 7.6 s of playback with audio and video decoding |
| Same session, second restart (22.5 s) | 22043 | Expected cue over the expected frame |
| `01` MP4, remux, external Arabic SRT (15 s) | 14014 | Arabic displayed over the expected part of the picture |
| `03` MKV, AC-3 → AAC, external English SRT (20 s) | 18023 | Expected cue over the expected frame |

- **Residual:** the picture lags the cues by the run's first video timestamp: 83 ms (`08`), 104 ms (`01`) and 92 ms (`03`), from FFprobe on the playlists and consistent with the burned-in clock. Subtracting that value from the shift would remove it (calculated, not tried in the browser). Runs from the start of a file have a similar offset of 62 ms.
- Before the seek fix in §5, the two MKV cases began one keyframe (2 s) early, so every cue after a restart was 2 s late relative to the picture. An automated test now compares the first picture of a restarted run with the source frame at the offset, and the position of a tone against it (within 50 ms), for remux and audio transcode.
- Not checked: perceived sync by ear, native HLS, other browsers, plain playback of the Windows-1252 and SDH/forced files after a seek, HEVC, long or irregular keyframe intervals, subtitles while a playlist is still growing, Cast.

### Subtitles from the internet

The player and the movie and episode pages offer *Find subtitles* ([UI-UX](UI-UX.md#subtitles-from-the-internet), [API](API.md#subtitle-search), [ADR-17](ARCHITECTURE.md#adr-17-subtitle-providers)).

- **Flow:** a click (or, when the profile has a subtitle language and the file has no subtitle in it, the opening of the player or of a movie page) → `GET` state → `POST` search → `search_subtitles` job asks SubDL and stores the offers → the page lists them → a click → `download_subtitle` job fetches the ZIP, takes the best subtitle file out of it (`srt`, `vtt`, `ass`, `ssa`, in that order), stores it, adds a `subtitles` row with `source = 'downloaded'` and converts it at once with the same `ConvertSubtitleJob` as every other subtitle, so a file that cannot be read is refused in the job and never offered → the page announces the new subtitle and the player adds it to its menu, chooses it and shows it, within the open session.
- **Query:** a movie by TMDB id when known, otherwise name and year; an episode by the show's TMDB id (or name), season and episode, never season packs. SubDL offers no search by file hash. Results are ranked by words shared with the video's file name, hearing-impaired ones last.
- **Storage:** the application's own folder `writable/subtitles/` (`pms.subtitlesPath`), files named by the SHA-256 of their content. It is refused when it overlaps a media root. Nothing is ever written below a media root. The converted WebVTT lives in the cache like every other.
- **Providers:** every provider with a key is asked and the results are merged; Subs.ro's carry no season or episode, so for an episode its season packs are kept when they name the season (or none) and the file is picked out of the archive by `S02E05`, `2x05` or the like in its name; an archive of one file is taken as it is (docs/ARCHITECTURE.md ADR-17).
- **Limits:** a transfer is stopped at 5 MiB (ZIP) or 2 MiB (search answer); an archive at most 200 entries; a subtitle file at most 2 MiB (`subtitles.maxSubtitleBytes`); the ZIP reader refuses encrypted, ZIP64, multi-disk and lying archives and checks size and CRC while inflating. The server makes at most 60 search requests and 30 downloads an hour (`subtitles.searchesPerHour`, `downloadsPerHour`), against SubDL's 2,000 requests and 300 anonymous downloads a day; results are reused for 12 hours.
- **Encoding:** the converter's rules above apply, with the language of the search as the hint for legacy code pages.
- **After a change of the video:** downloaded subtitles stay with the file's row and are converted again; they may no longer fit a replaced video.

### Web player (T6.4)

**Night mode for sound.** A switch beside picture-in-picture evens out loudness in the browser: the video element's sound goes through Web Audio (`createMediaElementSource`), a `DynamicsCompressorNode` (threshold −30 dBFS, ratio 6:1, knee 12 dB, attack 5 ms, release 250 ms), a gain that gives back half of what the compressor takes off a full-scale signal (+12.5 dB, ×4.2) and a limiter (−1 dBFS, 20:1, attack 1 ms) so that the gain never clips. Nothing is converted on the server; only the choice is kept (`profiles.night_audio`), so that it follows the person. Browsers keep an audio context silent until a person did something, so the graph is built at the first click or key press (a remembered choice shows as on until then, and the sound plays unchanged); once built, turning it off routes the sound straight on. Not offered while casting (the television plays its own sound) and not where the browser plays HLS itself (Safari on iPhone and iPad), whose Web Audio hears silence from such a stream **(validate)**. Both kinds of stream come from this server, so the element is never cross-origin. Whether the element's volume still applies before the graph, picture-in-picture and a hidden tab keep the sound going are expected from the Web Audio specification but were not tried in a browser **(validate)**.

The player (`/play/{media_file_id}`, `public/assets/js/player/`) declares what `canPlayType` reports and never claims audio track switching, so choosing another track starts a new session at the current position. HLS uses the vendored hls.js where Media Source exists and native HLS otherwise. Seeking inside the produced range is local; beyond it, or before the run's start, the player calls `seek` and waits for the new run. Text subtitles are fetched in file time and moved on the element's clock; choosing one needs no new session. A source that fails is reopened once at the same position (an ended grant, a network fault); a file that cannot be decoded in Direct Play is offered as a stream with AAC-only audio. Leaving the page ends the session.

Watch data (T6.5): the player begins at the position its page carries and [reports](API.md#progress-reports) the position in the file on play, every 10 s while playing, on pause, after a seek, when the page is hidden and at the end. Nothing is reported before something was played or moved, so opening a page leaves no trace. Reports go one at a time. A session that closes (page left, other audio track, failure) sends its last report with `release`, which stores and revokes in one request; if that does not get through, the session is stopped with `DELETE`. When a file ends, the following part or the next episode is offered; with the profile's autoplay it opens after 10 s, and after three such starts in a row the player asks whether anyone is still watching. The next file opens as a new page, so a browser that refuses to start playback without a click shows the play button **(validate on Firefox and Safari)**.

Manual matrix, 2026-12-05. **Only one browser has been checked**: the built-in Chromium 156 of the development environment (Windows, Docker Desktop, FFmpeg 7.1.5, [synthetic samples](TEST-MEDIA.md) plus a generated 20 min H.264 + AC-3 MKV). This Chromium reports MKV support.

| Case | Result in Chromium 156 |
|---|---|
| `01`, `02` (HEVC) MP4; `08`, `09`, `10` | Direct Play; picture and audio decoded |
| `03`, `04`, `05`, `12` (AC-3, DTS, E-AC-3) | Audio converted; picture and audio decoded |
| `06` audio menu | French AC-3 and German DTS: converted, resumed at the same position; back to the default track: Direct Play |
| `06` Arabic AAC 5.1 | **Fails**: remuxed with `-c copy`, Chromium cannot parse the audio (`CHUNK_DEMUXER_ERROR_APPEND_FAILED`); the player says it could not play it. The track has an unnamed channel layout (custom AAC configuration) **(validate)** as the cause |
| `09` after a Direct Play failure provoked by a script | Offered the converted stream, which played (remux) |
| `11` (4K HDR10) on an SDR screen | Refused with the HDR reason |
| Subtitles: external SRT (English, French Windows-1252, Arabic), ASS; embedded `mov_text`, SubRip | Cues loaded; Arabic and English seen on the picture; image subtitles listed but not selectable |
| `12`: seek ahead of the produced range, back before the run, three seeks within 0.3 s | New run each time, playback continued at the target |
| `12` after a restart at 15 min | Position and picture agree to the frame with the run's start subtracted; cue shown over its time |
| `12`: end of file, then play | Ends at 20:00 and starts again from 0 |
| `12`: grant revoked in the database while playing | A new session took over without an error |
| Leaving the page | No session left unrevoked; no token in container logs |
| Keyboard (←, →, ↓, K, Space, M, C), double tap, 360 px, Romanian | As described in [UI-UX](UI-UX.md#player) (keys and taps sent by script) |

Watch data check, 2026-12-06, again **only the built-in Chromium 156** (Windows, Docker Desktop), with generated 150 s H.264 + AAC MP4s (three episodes and a two-part movie) and one H.264 + AC-3 MKV episode; actions mostly sent by script, sound muted:

| Case | Result |
|---|---|
| Leaving while playing | The last position was stored and the session ended by that one request; no `DELETE` in the web server log |
| Opening the file again, Direct Play and converted stream | Playback began at the stored position |
| Seek in a converted stream (new run) | Reports in file time every 10 s; the timestamp in the picture agreed with the time shown |
| End of an episode | Offer with countdown; the next episode opened and played by itself |
| After three automatic starts (count set by script) | "Still watching?", no countdown; Esc closed it, N opened the next episode |
| End of the first of two parts (375 px, Romanian) | The second part offered and opened after the countdown; Cancel on another offer stayed on the page |

Not checked here: a phone hiding or discarding the page, back/forward cache, autoplay on the next page without earlier clicks, fullscreen (it ends when the next file opens).

**Not checked:** Chrome, Edge, Firefox, Safari (macOS and iOS, including native HLS and the `video.webkitEnterFullscreen` path), any Android browser, a real phone or touch screen; fullscreen and its hiding controls (the test pane grants none); perceived audio/video sync by ear; HDR screens; surround output; resuming after FFmpeg was stopped for idleness or after hours paused; a PIN profile locking during Direct Play; real household files; the target server.

## 8. Video transcoding (opt-in)

Off by default (PLY-03). An administrator switches it on in *Settings* (password confirmation, audit record), which shows a CPU warning; `pms.videoTranscodeEnabled` sets the default. Switching it off ends the sessions that convert video. No benchmark is enforced: P9 on the target server is still open **(validate)**.

- **Output:** one rendition, H.264 High 8-bit 4:2:0 and AAC, in the same HLS fMP4 as the other modes. The picture fits a 16:9 box whose height is the smaller of the server ceiling (720p or 1080p, default 1080p) and the client's `max_height`; it keeps its shape and is never enlarged. Bitrate caps by box height: 2.5 Mbit/s up to 480, 4.5 up to 720, 8 above. Frames flagged as interlaced are deinterlaced.
- **Software:** `libx264 -preset veryfast -crf 23`.
- **Segments and seeking:** a keyframe is forced every 6 s, so segments are equally long. A restart uses FFmpeg's accurate seek (`-ss` alone): the run begins at the requested position, and `actual_offset_ms` equals it. Audio is always re-encoded for the same reason. Subtitle shifting works as for the other modes (§7).
- **Picture subtitles:** the chosen track (embedded PGS, VobSub, DVB; external SUP, IDX+SUB) is scaled to the source video's width and laid on its bottom edge. The width is passed as a number: scaling by reference to the video (`rw`/`rh`) made FFmpeg buffer the film until the next cue (measured: no output before the end, about 1.2 GB at 640x360). Choosing or removing one starts a new session; the API marks the ones this client can have drawn with `burn_in`. They are never chosen by a profile's preferences, so nothing is converted unasked. An external file is read from its start and moved by `-itsoffset` (FFmpeg counts a subtitle file from its first cue, and seeking inside it loses the cue already on screen). Of a VobSub file with several languages only the first is drawn.
- **HDR:** not converted. Software tone mapping (`zscale` + `tonemap`, both in Debian's FFmpeg) is far too slow for the target hardware and was not validated, and without it the picture would be washed out; the file stays unplayable with the HDR reason, with or without a subtitle.
- **4K** sources are refused (`video_transcode_4k_unsupported`); no setting allows them.
- **Limits:** one conversion at a time (`pms.maxVideoTranscodes`), also counted among the streams of §5. A second one is refused with `transcode_limit_reached`.
- **Hardware encoding (validate: never run on hardware):** the setting *Encoder* chooses `software`, `vaapi` (Intel Quick Sync and AMD, `pms.videoAccelDevice`) or `nvenc`. The card also decodes where it can (`-hwaccel`); filtering stays on the CPU. FFmpeg's `qsv` encoder is not used: it needs a further runtime package, and VAAPI drives the same Intel hardware. A hardware run that ends or stalls before its first segment is repeated in software for that session and logged; a failure later fails the stream. `pms:doctor` and the health page encode a short test picture with the chosen encoder. Setup is in [DEPLOYMENT](DEPLOYMENT.md#docker-installation).
- **FFmpeg:** Debian trixie's 7.1.5 (both images) has `libx264`, `aac`, `h264_vaapi`, `h264_nvenc` and `h264_qsv`; it ships no VAAPI driver unless installed. It needs the GPL build (see [ARCHITECTURE](ARCHITECTURE.md#5-technology-and-licensing)).

Checked with generated media on the development machine (Docker Desktop on Windows, FFmpeg 7.1.5, automated tests): equal 6 s segments, a restarted run beginning at the requested frame, output sizes, burn-in of embedded and external PGS before and after a restart, a late cue in a subtitle file not delaying the first segment, and the fallback from VAAPI without a device. Not checked: speed on the target server (P9), real films, embedded VobSub and DVB, external IDX+SUB, interlaced sources, Cast, any graphics card.

## 9. Google Cast

Stage 1 is built (2026-12-10): the sender in the web player with Google's Default Media Receiver. Casting a movie or episode works in daily use at the owner's home (owner's report, 2026-12-21). Results per device and codec are not recorded yet, so the receiver details below stay marked **(validate)** and T1.7 and T7 stay open; the automated tests still run against a fake of the sender framework (`tests/js/cast.test.mjs`).

### Components

- **Switch:** casting is off by default. An administrator turns it on in *Settings* (or `pms.castEnabled`) and chooses the device the files are prepared for (§3; `pms.castDevice`). Switching it off ends running cast sessions.
- **Sender:** the player page (`public/assets/js/player/cast.js`, `cast-media.js`, `cast-view.js`). Only when casting is on and the server can be reached by a television does the page load `https://www.gstatic.com/cv/js/sender/v1/cast_sender.js?loadCastFramework=1` and allow it in its [policy](SECURITY.md#web-hardening). It shows Google's `<google-cast-launcher>` button, which the framework hides while no device is found. It needs a secure page and a browser with Cast support (Chrome on desktop and Android; not iOS) **(validate Edge)**.
- **Receiver, stage 1:** Default Media Receiver (`chrome.cast.media.DEFAULT_MEDIA_RECEIVER_APP_ID`). No registration. Sessions are joined with `ORIGIN_SCOPED`.
- **Receiver, stage 2** (not built, CST-04): custom Web Receiver served by PMS at `/cast-receiver/`. It reports progress directly with the grant, handles tracks and next episode. Needs a US$5 developer registration; unpublished receivers run only on registered test devices; published receiver URLs must use HTTPS.

### Network requirements

- The Cast device itself downloads media, so it must resolve the PMS hostname and trust its certificate. `localhost` and container names do not work.
- Recommended: a real domain, a DNS record pointing to the LAN address, a DNS-01 certificate. Check router DNS rebinding protection. **(validate)**
- The television is given addresses built from `app.baseURL` (`PMS_BASE_URL`), not from the address the sender's browser uses.
- PMS says why casting cannot work instead of offering it, from that address alone: not HTTPS; `localhost` or a loopback address; a private IP address, a name without a dot or one ending in `.local`, `.lan`, `.home`, `.internal`, `.home.arpa` and the like; or the image's private authority (`PMS_TLS_INTERNAL`, which sets `pms.castPrivateCertificate`). A public-looking name that only your DNS or your own authority serves is not detected.
- Media, playlist, subtitle and poster responses under `/stream/` send CORS headers; nothing else does. Preflights allow `Content-Type`, `Accept-Encoding` and `Range`, the three Google's sender documentation names (checked 2026-12-10). The origin is `*`: the requests carry no credentials. The same page says a wildcard cannot be used, in the context of protected content, which PMS has none of; if a device refuses, send its origin instead. **(validate)**

### Flow

1. The viewer presses the Cast button and chooses a device (or, already connected, presses *Play on TV*). Nothing is cast without such an action. Local playback ends, then the sender requests `POST /api/v1/playback` with `target: "cast"`.
2. The sender loads the absolute grant URL with title, poster, text tracks and position. HLS is announced as `application/x-mpegurl` with `hlsSegmentFormat` and `hlsVideoSegmentFormat` `FMP4`. For a stream it first waits until the run has reached the position.
3. The remote view drives the television: play/pause, seek, volume, mute, stop. A seek inside what the playlist lists moves the receiver; beyond it, or before the run's start, the sender calls `seek` and loads the new run.
4. **Subtitles** are side-loaded WebVTT tracks, switched with `editTracksInfo` after the sender has seen that the file is converted. A run that starts part way through needs the cues moved: the television fetches `…/subtitles/{id}.vtt?offset_ms=<actual_offset_ms>`. The run's first video timestamp (§5) is not known here, so cues may be early by about 0.1 s. **(validate)**
5. **Audio:** choosing another track makes a new session at the same position (§6).
6. **Progress:** the sender reports every 10 s while playing, on pause and seek, and once when its page is hidden or left; at the end it reports `ended`. The history says `cast`. **When the sender's page is closed or the phone sleeps, the television plays on and nothing more is saved** (CST-04).
7. **Disconnect:** the last position is reported, the grant ended and the local player opens there, paused.
8. **Next episode:** the sender offers it as the local player does (with autoplay after 10 s). Moving to another file while connected carries on casting there; any other page of the player opened while connected shows *Play on TV* and casts nothing by itself.

### Open points (validate on a device, T1.7)

- Side-loaded tracks with the Default Media Receiver, their appearance, and whether it fetches inactive ones.
- A growing (`EVENT`) playlist: that the receiver starts at the requested position and not at the live end, and what it shows as duration.
- Whether `customData` of the media comes back in its status; a page opened later takes over the television only through it, and only if it has the shape the sender writes (session id, `/stream/` addresses, http(s) base).
- A stream paused longer than the idle timeout: its files are removed (§5) and the receiver must cope with `503` while FFmpeg starts again.
- AC-3/E-AC-3 passthrough, HEVC in fMP4, the Cast button's colours, behaviour after the sender's browser reloads.

Terms to respect: cast only on user action, use the standard Cast button, no persistent storage or personal data in receiver logs, burn-in protection on idle screens.

## 10. Proof of concept — exit criteria

Run on the **target server** and a real Google TV.

| # | Experiment | Pass when |
|---|---|---|
| P1 | Authorized Direct Play via `X-Accel-Redirect` | Seeking works; expired or revoked token refused; CPU negligible |
| P2 | MKV → HLS fMP4 remux in browser | Starts in under 5 s; seek forward and back works; speed ≥ 5× real time |
| P3 | Audio-only transcode (DTS/AC-3 → AAC) | In sync after seeks; speed ≥ 5× |
| P4 | Subtitles: external SRT and embedded text, browser | Correct language characters; in sync after seek; extraction time recorded |
| P5 | Cast Direct Play MP4 with the Default Media Receiver over HTTPS | Plays, controls work, subtitles display |
| P6 | Cast HLS remux of H.264 and HEVC | Plays and seeks; audio selection works |
| P7 | Custom receiver progress | Progress saved with the sender closed |
| P8 | Resource measurement | RAM, CPU, disk I/O for 2 remux plus 2 Direct Play recorded; per-segment PHP cost acceptable |
| P9 | Video transcode benchmark | Real-time factor recorded; decision on whether to offer it |

Results are recorded in this file and update the ADRs.

### P1 results — development machine only (2026-12-04)

Docker Desktop on Windows, a generated 120 s 720p H.264/AAC MP4 of 87 MiB. **P1 is not passed yet:** it still has to run on the target server.

| Check | Result |
|---|---|
| Full download, middle and suffix ranges | Byte-identical; 206 and 416 as expected |
| Seeking in the built-in Chromium browser | Four seeks, 126–316 ms, playback continued |
| File name with spaces, `#`, `%`, `?` and non-ASCII | Served correctly |
| Revoked, expired (lifetime and idle), other file, direct internal path | 404 |
| Revocation during an open response | New requests refused; the open response completed |
| Tokens of the test grants in container logs, application logs, debug toolbar files | None found, including with an unreadable file, database down and PHP down |
| Authorized 64 KiB range request, production mode | median 68 ms, p95 93 ms |
| Same machine: `/ping` (framework only) and a static file | median 55 ms and 5 ms |
| Container CPU while one client read at 1 MB/s | Nginx 0.03 %, PHP 5 % (single sample) |

Most of the per-request time is framework start-up, probably inflated by the Windows bind mount. Measure again on the server before judging ADR-05 for HLS segments.

### P2 and P3 results — development machine only (2026-12-04)

Docker Desktop on Windows, FFmpeg 7.1, a generated 600 s 1080p H.264 MKV of 671 MiB with AAC stereo and DTS 5.1 audio, a keyframe every 2 s. **P2 and P3 are not passed yet:** they still have to run on the target server with real files.

| Check | Result |
|---|---|
| Remux, unthrottled | 102× real time |
| DTS 5.1 → AAC 5.1 with video copied, unthrottled | 23× real time |
| First playlist with a segment after the grant | remux 0.8 s, audio transcode 0.7 s |
| Restart at 401 s | new playlist about 1.2 s after the request; run began at the keyframe at 400.0 s |
| Finished playlist, native HLS in Chromium 156 | starts at 0; duration 599.9 s; seeks to 300, 5, 590 and 45 s took 138–144 ms; audio and video decoded |
| Growing playlist, native HLS in Chromium 156 | starts at 0 and plays, but duration is infinite and nothing is seekable |
| Growing playlist, hls.js 1.7.4 (audio transcode, read rate 2×) | playback after 285 ms; duration finite and growing; seeks to 50, 5, 60 and 20 s inside the produced range took 3–163 ms; audio and video decoded; no player errors |
| hls.js after a restart at 401 s | plays from the start of the new run; a seek to 40 s while only 6 s were listed stopped at the end and playback went on; later seeks to 40, 10 and 55 s took 2–18 ms |
| Same run after FFmpeg finished | duration 199.97 s; seek to 190 s took 151 ms; played to the end |
| First timestamps after that restart | video keyframe at 0.020 s, first AAC packet at 0.000 s; allowing one AAC priming frame (21 ms), about 1 ms apart. Timestamps only; not judged by ear |
| Revocation | FFmpeg stopped, files removed, requests refused |
| No requests for 105 s (read rate lowered to 1× for the check) | FFmpeg stopped, files removed; next request restarted it |
| Supervisor stop, and start before migrations | stopped in 1.3 s; retries until the database is ready |
| Tokens of test grants in logs | none found |

The restart rows above were measured with the earlier seek arguments (§5) on a file whose timestamps showed no offset error; they were not repeated. Not checked: perceived audio/video sync, hls.js in other browsers or with plain remux, HEVC, real-world files with irregular keyframes or non-zero start times, resource use with two concurrent streams (P8), any Cast device.

