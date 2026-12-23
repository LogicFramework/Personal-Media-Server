# Show HN — Wednesday 2026-12-23, 15:00 (Romania)

Rule for every text here: say what this project does and why it suits its users. Never say why not another
platform, not even when asked (see "Ready answers").

Draft only: HN readers notice text that is not the author's own. Read it aloud and change whatever does not sound
like you. Check the version number on the day (0.4.1 today).

---

## Submission

**Title** (HN limit: 80 characters; pick one):

- `Show HN: Personal Media Server – self-hosted movies and TV for a household` (74)
- `Show HN: A self-hosted movie server where family sign in with an emailed code` (77)
- `Show HN: Personal Media Server – my family's movies, read-only media, one image` (79)

**URL:** https://github.com/LogicFramework/Personal-Media-Server

**Text:** leave empty when giving a URL, and post the text below as the first comment right after submitting.

---

## First comment

Hi HN, I built this for my own family. I wanted our films and shows on a box at home, watched in the browser or cast to the TV, without anyone in the family making an account anywhere else.

A few decisions shaped it:

- Sign-in is by invitation. I invite someone by email, and they sign in with a code sent to that address. No passwords for relatives to forget, no public sign-up.
- The server never changes the media. The folder is mounted read-only, no code path writes under it, and a missing or empty folder (an unplugged disk, a NAS that is down) never deletes the library or anyone's watch history. Tests enforce both.
- Direct Play first. The file goes to the player as it is; when only the container or the audio is the problem, it repackages the stream or converts just the audio. Video transcoding exists but is off by default, so a small box is enough and the CPU never gets busy without me knowing.
- It is small to run: one Docker image with the web server, worker, scheduler and FFmpeg, one SQLite file, and a daily backup. PHP 8.4 with CodeIgniter 4, vanilla JS, no build step.
- Each member sees only the libraries or titles I give them, with an optional age limit and limits on streams and devices.

Around that: posters and details from TMDB, NFO files read (never written), audio and subtitle tracks including styled ASS/SSA, resume, Google Cast, a TV mode for remotes, and watch history import from Jellyfin, Emby or Plex. There is a 45-second demo: https://youtu.be/0VCh7bGQiHs

It is early (v0.4.1). Playback and Cast are in daily use at home, but other TVs and Cast devices are still being tried, and the import and the Sonarr/Radarr hooks were tested only against simulated servers. Reports from real setups are what I would value most.

On how it was made: much of the code was written with an AI coding assistant (Claude). I designed it and reviewed and tested every change; the parts that matter for safety (authorization, the sign-in codes, scanning that never touches media files, playback decisions) have tests, and a full security scan was run and its findings fixed.

MIT licensed. Happy to answer anything.

---

## Ready answers

**Why build another one? / How is it different from X?**
Answer with this project's own choices, never with what is wrong elsewhere:
> I built it for how my family watches: sign-in by an emailed code, media that the server can never change, one image with SQLite, and transcoding off unless I turn it on. If you want to try it next to what you use now, it can import watch history from Jellyfin, Emby or Plex.

**Why PHP?**
> It is what I know best, and it fits the shape of the thing: request/response pages, a job worker, a scheduler. The web process never runs external programs; only CLI workers start FFmpeg, with argument arrays and no shell.

**Why SQLite?**
> One household, one file. Backups are a file copy (it makes one every day and before a migration), and there is no database server to run.

**Is it safe to put on the internet?**
> Sign-in needs HTTPS (or localhost), there is no public sign-up, administrators can turn on two-factor sign-in, every route needs authentication unless listed, and media is served only through playback grants that expire and can be revoked. It is young, so a VPN or a reverse proxy you trust is the careful choice for now.

**How much was AI? Can it be trusted?**
> A lot of the typing was AI; the decisions, the review and the testing were mine. The rules that matter are written down (docs/SECURITY.md) and covered by tests, and the code is open, so please point at anything that looks wrong.

**Apps?**
> The web player works in phone and TV browsers, with a TV mode for remotes, and Google Cast is built in. An Android app (phones, tablets, Google TV) is being prepared for Google Play; it has no release yet.

**Hardware transcoding?**
> Video transcoding is off by default because the aim is to play files as they are. When it is on, it runs in software, or on Intel/AMD graphics through VAAPI or on NVIDIA through NVENC. Honest caveat: the hardware paths have not been run on a real card yet, and if one fails before its first segment the stream falls back to software. Reports are very welcome.

---

## On the day

- Submit in the US morning (around 8–10 am Eastern, 3–5 pm in Romania); this is common advice, not an HN rule.
- Post the first comment straight away, then stay for the first few hours and answer every question.
- Do not ask anyone for upvotes or share the link asking for votes: HN penalizes it.
