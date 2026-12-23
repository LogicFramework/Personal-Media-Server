# r/selfhosted — Friday 2026-12-25, 15:00 (Romania)

The project started on 2026-12-04, so on 2026-12-25 it is three weeks old. As reported in 2026 (not checked
against the live rules: Reddit is blocked for Claude), r/selfhosted takes projects younger than three months only on
Fridays, as a comment in that week's **New Project Megathread**, and a bot asks the poster how AI was involved.
Before posting, read the sidebar and the pinned megathread, and follow its template if it differs from the one below.

Check the version number on the day (0.4.1 today).

---

## 1. Comment in the New Project Megathread

**Project Name:** Personal Media Server

**Repo:** https://github.com/LogicFramework/Personal-Media-Server

**Demo (45 s):** https://youtu.be/0VCh7bGQiHs

**Description:**

A self-hosted movie and TV server I built for my own family. The idea is a small, private server where nobody needs an account anywhere else: you invite people by email and they sign in with a code sent to them, so there are no passwords to forget.

- **Direct Play first.** The file goes to the player as it is. Transcoding exists but is off until you switch it on, so a small box or an old NAS is enough.
- **Read-only media.** The media folder is mounted `:ro` and no code path writes to it. A missing or empty folder never deletes the library or the watch history.
- **One Docker image.** Web server, worker, scheduler and FFmpeg, one SQLite file, a daily backup. `docker compose pull && docker compose up -d` to update.
- **For a household.** Per-member access to chosen libraries or titles, age limits, stream and device limits, and a page showing who watches what.
- **Library.** Scans on a schedule, matches against TMDB, reads NFO files from Kodi/Jellyfin/tinyMediaManager (never writes them), and Sonarr/Radarr can trigger a scan.
- **Playing.** Web player with audio and subtitle tracks (styled ASS/SSA too), resume, Google Cast. Watch history can be imported from Jellyfin, Emby or Plex.

It is early (v0.4.1). Playback and Cast are in daily use at my home, but other TVs and Cast devices are still being tried, and the Jellyfin/Plex import and the Sonarr/Radarr hooks were tested against simulated servers only. Bug reports from real setups are the most useful thing I could get. An Android app is being prepared for Google Play; it has no release yet.

Stack: PHP 8.4, CodeIgniter 4, SQLite, vanilla JS. MIT license.

**AI Involvement:** Much of the code was written with an AI coding assistant (Claude). I designed it, reviewed and tested every change, and the repo has tests for authorization, sign-in codes, scanning safety and playback decisions. A full security scan was run and its findings fixed. This post was written with the help of AI too.

---

## 2. Reply to the bot (if it asks how AI is involved)

> AI-assisted: most of the code was written with Claude and reviewed and tested by me; the design and the decisions are mine. The post was written with the help of AI too. The repo has tests for the security-relevant parts (authorization, sign-in codes, scanning never touching media files) and a security scan was run.

If the bot asks for a number on a scale, read its scale on the day and pick the honest one: AI wrote much of the code, a person directed, reviewed and tested it.

---

## 3. If a standalone post is allowed instead

**Title:** `Personal Media Server: a small self-hosted movie/TV server for a household — invite by email, sign in with a code, read-only media`

**Body:** the description above, starting from "A self-hosted movie and TV server I built…", followed by the AI Involvement paragraph.

---

## 4. Ready answers for the first hours

**Why another media server? / How is it different from X?**
(Answer with what this one is for, never with what is wrong elsewhere.)
I built it for my own family, around a few choices: relatives sign in with a code sent to their email, so there are no passwords to forget; the media folder is mounted read-only by design; everything is one image with one SQLite file; and video transcoding stays off unless I turn it on, so it runs on small hardware. If you want to try it next to what you use now, it can import watch history from Jellyfin, Emby or Plex.

**Does it transcode?**
Video transcoding is there (FFmpeg is in the image) but off by default. Direct Play comes first; when the container or the audio is the problem, it can repackage the stream or convert only the audio. A file that would need its video converted does not play until you turn transcoding on, so the CPU never gets busy without you knowing.

**Is it safe to expose to the internet?**
Sign-in needs HTTPS (or localhost). There is no public sign-up, administrators can use two-factor sign-in, and media is only served through playback grants that expire and can be revoked. It is still young, so a VPN or a reverse proxy you trust is the careful choice.

**Mobile/TV apps?**
The web player works in phone and TV browsers, with a TV mode for remotes. Google Cast is built in. An Android app is being prepared for Google Play and is not released yet.

**"Vibe-coded?"**
AI wrote a lot of the code, yes. I review and test every change, the rules that matter (never write to media, every route needs authentication, no secrets in logs) are covered by tests, and the issues are open if you find something.

---

Sources for the rules: [lodesong issue #549](https://github.com/FindMalek/lodesong/issues/549), [The Vibe Code Backlash](https://blog.petieclark.com/the-vibe-code-backlash-is-real-and-im-somewhere-in-the-middle/).
