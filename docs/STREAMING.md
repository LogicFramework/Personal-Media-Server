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
| Remux | Codecs supported, container or audio selection is not | low, I/O bound | HLS fMP4, `-c copy` |
| Audio transcode | Video supported, audio not | low–moderate | HLS fMP4, `-c:v copy -c:a aac` |
| Video transcode | Video codec/level/HDR unsupported or image subtitle burn-in | very high | HLS, **disabled by default** |
| Unplayable | Required mode is not allowed | — | Clear reason to the user |

## 3. Decision engine

A pure, unit-tested function: `(media streams, client capability profile, requested tracks, server policy) → (mode, tracks, reasons)`.

- Browser capabilities are detected with `canPlayType`, `MediaSource.isTypeSupported` and `navigator.mediaCapabilities`.
- Cast capabilities come from a server-side device profile selected by the administrator or the sender. A custom receiver can refine it with `canDisplayType()`.
- HDR content goes only to clients that declare HDR. No tone mapping.
- 10-bit H.264 and unusual profiles are treated as unsupported unless declared.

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

## 4. Playback authorization

1. The signed-in profile calls `POST /api/v1/playback`.
2. PMS creates a `playback_sessions` row and a 256-bit random token; only its hash is stored.
3. Media URLs are `/stream/{token}/…`. One grant covers one profile, one media file and its subtitles and segments.
4. Each request: hash lookup, expiry, revocation, profile still allowed → `X-Accel-Redirect` to an `internal` Nginx location.
5. Lifetime: sliding 4 hours of inactivity, 24 hours absolute. Revoked on stop, sign-out, password or PIN change, or by an administrator.

Grants are not bound to an IP address, because the Cast device differs from the sender. Redirect paths are built only from database records and URL-encoded.

## 5. HLS pipeline (remux and transcode)

- The supervisor runs FFmpeg with an argument array (no shell), writing init and media segments to `cache/hls/{session}/`.
- fMP4 segments, target 6 s. With `-c copy`, segments can only cut on keyframes, so real durations vary.
- Playlist type `EVENT`; it becomes complete when FFmpeg finishes.
- Seeking inside the produced range is local. Beyond it, FFmpeg restarts with `-ss` at the target and `start_offset_ms` is updated. The player always shows and reports **source** time. **(validate)**
- Read rate is throttled after an initial burst so a stream does not copy an entire large file needlessly.
- Idle sessions (no requests or progress for 90 s) are stopped; paused sessions keep their cache for a longer grace period.
- Limits (defaults): 2 remux/audio, 1 video transcode; cache cap 20 GB; thread cap for video transcoding.
- Orphaned processes and directories are cleaned at supervisor start.

Alternatives to compare in the PoC: a playlist precomputed from a keyframe index with on-demand segments; remuxing to a cached MP4 and Direct Playing it.

## 6. Audio tracks

- Direct Play: browsers generally cannot switch audio tracks in progressive files, so choosing a non-default track in a browser uses remux.
- Remux/transcode: one selected audio track is mapped; switching restarts at the current position. Alternate HLS audio renditions are a later improvement.
- Cast: whether the receiver can switch tracks in progressive MP4 is not documented on the pages checked. **(validate)**
- Multichannel to AAC: keep up to 5.1 where the client supports it, otherwise downmix to stereo.

## 7. Subtitles

| Input | Handling |
|---|---|
| External SRT, VTT | Detect encoding, convert to UTF-8 WebVTT in cache |
| External ASS/SSA | Convert to WebVTT; styling is lost |
| Embedded text | Extract to WebVTT in a background job (reads the whole file); cache |
| Image (PGS, VobSub, DVB) | Listed but unsupported without video transcoding |

- External files are matched by base name with optional language, `forced` and `sdh` suffixes, in the same folder or a `Subs` folder.
- When an HLS run starts at an offset, subtitle cues and media timestamps must agree. **(validate)**
- The web player supports a manual delay adjustment.

## 8. Video transcoding (opt-in)

- Off by default; enabling shows a warning and requires a benchmark on the host.
- H.264 output, fast preset, 720p or 1080p ceiling, one at a time. 4K sources are refused unless the benchmark allows them.
- Needs an FFmpeg build with libx264 (GPL; see [ARCHITECTURE](ARCHITECTURE.md#5-technology-and-licensing)).
- Hardware acceleration is considered only if Q-03 reveals a usable integrated GPU.

## 9. Google Cast

### Components

- **Sender:** web player using the Cast Web Sender SDK, loaded from `gstatic.com` only when casting is enabled. Requires HTTPS and a supporting browser (Mac, Windows, Linux, ChromeOS, Android). Not available on iOS browsers.
- **Receiver, stage 1:** Default Media Receiver. No registration. Media, text tracks and metadata are passed by the sender. **(validate side-loaded tracks)**
- **Receiver, stage 2:** custom Web Receiver served by PMS at `/cast-receiver/`. It reports progress directly with the grant, handles tracks and next episode. Needs a US$5 developer registration; unpublished receivers run only on registered test devices; published receiver URLs must use HTTPS.

### Network requirements

- The Cast device itself downloads media, so it must resolve the PMS hostname and trust its certificate. `localhost` and container names do not work.
- Recommended: a real domain, a DNS record pointing to the LAN address, a DNS-01 certificate. Check router DNS rebinding protection. **(validate)**
- Media, playlist and subtitle responses send CORS headers.

### Flow

1. User presses Cast; sender requests `POST /api/v1/playback` with `target: "cast"`.
2. Sender loads the absolute grant URL, setting the content type and, for HLS, the fMP4 segment format.
3. Progress: the sender posts while connected; the custom receiver posts on its own.
4. Next episode: stage 1 is sender-driven; stage 2 lets the receiver request a follow-up grant through a narrowly scoped endpoint (design in the PoC).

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
