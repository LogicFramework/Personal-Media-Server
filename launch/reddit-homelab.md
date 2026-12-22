# r/homelab — week of 2027-01-18 (one community a day, after r/selfhosted and Show HN)

Rule for every text here: say what this project does and why it suits a home lab. Never say why not another
platform, not even when asked.

As reported in 2026 (not checked against the live rules: Reddit is blocked for Claude), r/homelab wants software
posts under the **Project: Software** flair, with a line saying whether AI or an LLM was used. Read the sidebar on the
day. r/homelab cares about hardware, so the post leads with the box it runs on: fill in the **[brackets]** with your
real setup, or drop those lines. Check the version number on the day (0.4.1 today).

---

## Title (pick one)

- `My family's movie server: one container on [your box], media read-only from the NAS`
- `Built a small self-hosted movie/TV server for my household – runs on [your box], reads the NAS share read-only`

**Flair:** Project: Software

**Picture:** the first image of the post can be `docs/images/home.jpg`, or a photo of the box itself, which r/homelab
likes more than screenshots.

---

## Body

I built a movie and TV server for my family and it has been running at home for a few weeks, so here is the setup and the project.

**The hardware**
- Server: **[model, CPU, RAM, disk]**, running Docker
- Media: on **[the NAS model]**, shared over SMB and mounted by Docker itself, read-only
- Watching: browsers on laptops and phones, and the TV through Google Cast **[and the TV models you use]**

**How it fits a lab**
- **One container.** Web server, worker, scheduler and FFmpeg in one image, with one SQLite file and a daily backup. Images for amd64 and arm64.
- **Media is read-only.** The media folders (up to four, more with an extra compose file) are mounted `:ro`, and no code path writes under them. If the NAS is off or the share comes up empty, nothing in the library or the watch history is deleted; it comes back when the share does.
- **Light on the CPU.** Direct Play first: the file goes to the player as it is. When only the container or the audio does not suit the device, it repackages the stream or converts just the audio. Video transcoding is off until you switch it on, so the box stays quiet.
- **The database stays local.** SQLite lives in a Docker volume on the server's own disk; only the media comes over the network.
- **Fits the rest of the stack.** Sonarr and Radarr can trigger a scan, news can go out over ntfy or a webhook, and NFO files from Kodi, Jellyfin, tinyMediaManager, Radarr or Sonarr are read (never written).
- **Family access.** I invite people by email and they sign in with a code sent to them: no passwords, no public sign-up. Each person sees only the libraries or titles I give them, with an optional age limit and limits on streams and devices.

Repo: https://github.com/LogicFramework/Personal-Media-Server
Demo (45 s): https://youtu.be/0VCh7bGQiHs

It is early (v0.4.1). Playback and Cast are in daily use here, but other TVs and Cast devices are still being tried. The arm64 image is built in CI but has not run on a real device yet, hardware transcoding (VAAPI, NVENC) has not been run on a real card, and the Sonarr/Radarr hooks were tested against simulated servers. If you have any of that in your lab, a report would help a lot.

**AI use:** much of the code was written with an AI coding assistant (Claude); I designed it and reviewed and tested every change, and the safety rules (never write to media, every route needs sign-in) are covered by tests. This post was written with the help of AI too.

---

## Ready answers

**What does it idle at / how much RAM?**
Measure it on your box before the post (`docker stats`) and give the real number; there is no measured figure in the docs yet.

**Will it run on a Pi / arm64?**
> There is an arm64 image, but it has only been built in CI, not run on a device yet. If you try it on a Pi, I would love to hear how Direct Play goes.

**Can the database go on the NAS too?**
> Better not: SQLite needs working file locks, which network shares often do not give. Keep the Docker volume on the server's local disk; only the media should come over the network.

**Hardware transcoding?**
> Optional: VAAPI for Intel and AMD graphics, NVENC for NVIDIA. It has not been run on a real card yet, so treat it as untested; a run that fails before its first segment falls back to software.

**Why another media server? / How is it different from X?**
(Answer with what this one is for, never with what is wrong elsewhere.)
> I built it for how my family watches: sign-in by an emailed code, media the server can never change, one container with SQLite, and transcoding off unless I turn it on. If you want to try it next to what you run now, it can import watch history from Jellyfin, Emby or Plex.

**Remote access?**
> Sign-in needs HTTPS (or localhost). The installer can set up HTTPS on the home network, or you put it behind your own reverse proxy with a domain. It is young, so a VPN for access from outside is the careful choice for now.
