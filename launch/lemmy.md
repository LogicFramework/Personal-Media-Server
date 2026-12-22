# Lemmy — Wednesday 2026-12-23, 15:24 !selfhosted; Thursday 2026-12-24, 15:00 !opensource (Romania)

Rule for every text here: say what this project does and why it suits its users. Never say why not another
platform, not even when asked.

Rules read on 2026-12-22 from the communities themselves (sidebar and the pinned rules posts):

**!selfhosted@lemmy.world** (the main one)
- The account must be **at least 30 days old** and take part in self-hosting communities. No exceptions, not even for
  free software. Post from an account that has been commenting there for a while.
- A project that is fully open source and self-hostable without payment is exempt from the "10% self-promotion" cap.
- The title must carry a tag: **[AIP]** (a project that used AI in any way). Without the AI disclosure below, the post
  is removed.
- Disclosure: for each area (Design, Implementation, Testing, Documentation, Review, Deployment) a level: **Hint,
  Assisted, Pair or Generated**. The levels below are my reading of how the project was made: **check and correct
  them, they are your declaration.**
- Do not paste the README; give context in the post. No mass-posting: one community a day.

**!opensource@lemmy.ml** (optional)
- Rules: posts relevant to open source, no NSFW, no hate. Nothing about self-promotion or AI, but disclose it anyway:
  Lemmy readers care.

Check the version number on the day (0.4.1 today).

---

## !selfhosted@lemmy.world

**Title:** `[AIP] Personal Media Server – a self-hosted movie and TV server for a household`

**URL:** https://github.com/LogicFramework/Personal-Media-Server

**Body:**

I built a movie and TV server for my family and have been using it at home for a few weeks. It is free software (MIT), with no paid tier and no telemetry, analytics, remote fonts or CDNs. Out of the box it talks to TMDB (posters and details, with your free token) and to GitHub to check for a newer version; anything else, like subtitle search or Google Cast, is off until you turn it on.

What it is built around:

- **No account anywhere else.** There is no central login and no relay; every server stands alone. I invite people by email and they sign in with a code sent to them, so relatives have no password to forget, and there is no public sign-up.
- **Your files stay yours.** The media folders are mounted read-only and no code path writes under them. A folder that goes missing or comes up empty never deletes the library or anyone's watch history.
- **Direct Play first.** The file goes to the player as it is; when only the container or the audio is the problem it repackages the stream or converts just the audio. Video transcoding is off until you switch it on, so it runs on small hardware.
- **One container.** Web server, worker, scheduler and FFmpeg in one image (amd64 and arm64), one SQLite file, a daily backup.
- **For a household.** Each person sees only the libraries or titles you give them, with an optional age limit and limits on streams and devices.

It also reads NFO files (never writes them), plays audio and subtitle tracks including styled ASS/SSA, casts with Google Cast, has a TV mode for remotes, takes scan triggers from Sonarr and Radarr, and can import watch history from Jellyfin, Emby or Plex.

It is early (v0.4.1). Playback and Cast are in daily use here; other TVs, the arm64 image and hardware transcoding have not been tried on real devices yet. Bug reports from real setups would help the most.

Demo (45 s): https://youtu.be/0VCh7bGQiHs

**AI disclosure** (AIP). Much of the code was written with an AI coding assistant (Claude). I decided what to build, reviewed and tested the changes, and the rules that protect your data (never write to media, every route needs sign-in, no secrets in logs) are covered by tests.

- Design: Pair
- Implementation: Generated
- Testing: Generated
- Documentation: Generated
- Review: Pair
- Deployment: Assisted

This post was written with the help of AI too.

---

## !opensource@lemmy.ml

**Title:** `Personal Media Server: an MIT-licensed, self-hosted movie and TV server for a household`

**URL:** https://github.com/LogicFramework/Personal-Media-Server

**Body:** the same text as above, starting with the paragraph about it being free software, and the same AI
disclosure at the end (no tag needed here).

---

## Ready answers

**Why another media server? / How is it different from X?**
(Answer with what this one is for, never with what is wrong elsewhere.)
> I built it for how my family watches: sign-in by an emailed code, media the server can never change, one container with SQLite, and transcoding off unless I turn it on. If you want to try it next to what you use now, it can import watch history from Jellyfin, Emby or Plex.

**Does it phone home or collect anything?**
> No telemetry, analytics, remote fonts or CDNs. The server talks to TMDB for details and pictures (with your token) and to GitHub to check for a newer version. Only if you set them up: subtitle search (SubDL, subs.ro), Google Cast, ntfy or webhooks, and a Jellyfin/Emby/Plex server while you import from it. The browser never talks to TMDB: pictures are downloaded and served by your server. Everything that leaves the server is listed in docs/PRIVACY.md.

**Why the AI? / I don't run AI-written code.**
> Fair. The AI did much of the typing; the design decisions, the review and the testing are mine, the safety rules are written down in docs/SECURITY.md and covered by tests, and the code is open to read. If something looks wrong, an issue is very welcome.

**Will there be a paid version?**
> No plans. It is MIT and meant to stay free, with nothing locked behind a payment.

**Is it safe to expose?**
> Sign-in needs HTTPS (or localhost), there is no public sign-up, administrators can turn on two-factor sign-in, and media is served only through playback grants that expire and can be revoked. It is young, so a VPN for access from outside is the careful choice for now.
