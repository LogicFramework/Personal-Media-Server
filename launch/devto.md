<!--
dev.to — date not fixed yet (the plan has Reddit 01-08, Show HN 01-12, r/homelab and Lemmy the week of 01-18).

Notes for posting (rules read on 2026-12-22 from dev.to's AI guidelines, terms and editor guide):
- DEV removes posts made "primarily for the purposes of promotion". So this is an article about how the server was
  built, with a link to the repo at the end, not an announcement.
- An article written with AI help must say so in the article; the disclosure is at the end, and the front matter has
  ai_disclosure_level: some_ai. Check every fact before publishing (DEV asks for it): the details below come from
  docs/ on 2026-12-22.
- Never say why not another platform. Naming Jellyfin, Emby or Plex as import sources is a fact, not a comparison.
- Cover: upload launch/devto-cover.jpg in the editor (2000x840, the 1000x420 shape DEV recommends), or put its URL in
  cover_image.
- Paste from the line "---" below into DEV's markdown editor. Check the version number on the day (0.4.0 today).
- Draft only: read it aloud and change whatever does not sound like you.
-->
---
title: Five rules I gave my family's media server, and how the code keeps them
published: false
description: A self-hosted movie and TV server built around five rules, from a read-only media folder to playback grants that are checked on every request.
tags: selfhosted, php, docker, opensource
ai_disclosure_level: some_ai
---

I wanted our films and shows on a box at home, watched in the browser or cast to the TV, without anyone in the family making an account anywhere else. So I built [Personal Media Server](https://github.com/LogicFramework/Personal-Media-Server), and before writing much code I wrote down five rules it must never break.

Rules on paper are easy. What I found more interesting is turning each one into something the code enforces, so that breaking it takes effort instead of a slip. Here are the five, and how each is kept.

## 1. Never change the media files

A media server reads files that often took years to collect. Mine must never modify, rename, move or delete one of them.

The first guard is the cheapest: Docker mounts every media folder read-only.

```yaml
volumes:
  - ${PMS_MEDIA_PATH}:/media/main:ro
```

Even a bug cannot write there. The second guard is a rule for the code itself: no code path writes under a media root. Pictures, subtitles found online and anything else the server makes go to its own data volume. Even NFO files left by other tools are read and never written back.

## 2. A missing folder is not a deletion

This one came from imagining a bad evening: the NAS is off, the server scans, finds nothing, and "cleans up" the library, taking everyone's watch history with it.

So a scan deletes nothing. A file it cannot find becomes `missing`, with the time it went missing. A folder that cannot be listed, or that suddenly holds no video while the library has entries for it, is left untouched, and the scan is recorded as `incomplete` instead of `completed`. If a folder really was emptied on purpose, an administrator confirms it with `library:scan --accept-empty`. Entries are removed only on request.

Files that move get the same care: a file is fingerprinted by its size and a SHA-256 of its first and last 64 KiB, so when one file disappears and an identical one appears in the same library, it is the same file moved, and its history stays with it.

## 3. The web process never starts a program

FFmpeg is the most powerful thing on the server, so it is kept furthest from user input. PHP-FPM, which answers web requests, never starts a process at all. To ask for a stream it writes a `playback_sessions` row; a supervisor running as a CLI worker picks it up and starts FFmpeg.

When a program does run, it runs from an argument array, never through a shell, so a file name can never become a command. Paths cannot be read as options or protocols, FFmpeg may only open local files, and the stream process starts with fewer rights. A long transcode never ties up a web worker either.

## 4. Play the file as it is

The family's hardware is modest, and the media are mostly files that the browser and the TV can already play. So the server decides per file and per device how little it can do:

| Mode | When | CPU |
|---|---|---|
| Direct Play | container, video and audio all supported | negligible |
| Remux | codecs supported, container or audio selection not | low |
| Audio transcode | video supported, audio not | low to moderate |
| Video transcode | video not supported | very high, **off by default** |
| Unplayable | the needed mode is not allowed | a clear reason to the user |

Video transcoding exists, but stays off until an administrator turns it on. If a file would need it, the user sees why it cannot play, and the CPU never gets busy without anyone knowing.

## 5. Media only through a grant

Every page needs a sign-in, but a Cast device fetches the file itself, without the browser's session, and a plain file address would work for anyone who copied it. So media is never served by its path. Starting playback creates a grant for one account and one file, and the player gets an address like `/stream/{token}/…`.

On every request the server looks up the token's hash, checks expiry and revocation, and then checks the whole permission again: the account is active, the library or the title is still shared with it, the file is still where it was, and the password has not changed since the grant was made. Only then does it hand the file to Nginx through `X-Accel-Redirect` to an internal location, so PHP never streams the bytes itself.

A grant lives four hours without use and 24 hours at most, and is revoked on stop, sign-out, a password change or the end of someone's access.

## A bonus: no passwords for the family

My relatives will not remember another password, so members sign in with a code sent to their email: six digits, valid 15 minutes, single use, five wrong guesses at most. Only a keyed hash of it is stored. The answer to "send me a code" is the same for any well-formed address, and the mail goes out after the response, so nobody can find out who has an account. There is no public sign-up: the administrator invites people.

## Writing the rules down, for people and for the AI

Much of this code was written with an AI coding assistant, and that is where the written rules paid off most. They live in a short file the assistant reads at the start of every session, as a numbered list of things that must never happen: never write under a media root, never run a process from the web tier, every route needs a sign-in, a missing folder never deletes data, no secrets in logs.

An assistant forgets the last conversation, but it reads that file every time. The rules I care about are also the ones with tests: authorization, sign-in codes, scanning safety and playback decisions all have them, so a change that breaks a rule fails the suite, whoever wrote it, and a release is published only when every check passes.

## Where it stands

It is early (v0.4.0): one Docker image with the web server, worker, scheduler and FFmpeg, one SQLite file and a daily backup, MIT licensed. Playback and Google Cast are in daily use at home; other TVs and Cast devices are still being tried. It also reads NFO files, plays styled subtitles, and can import watch history from Jellyfin, Emby or Plex.

There is a [45-second demo](https://youtu.be/0VCh7bGQiHs), and the code is on [GitHub](https://github.com/LogicFramework/Personal-Media-Server). If you run media at home, I would be glad to hear which of these rules you would add to, or what you would do differently.

---

*This article was written with the help of AI, and much of the project's code was written with an AI coding assistant; I designed the project, reviewed and tested the changes, and checked every fact here against the code and its documentation.*
