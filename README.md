# Personal Media Server

[![Release](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/release.yml/badge.svg)](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/release.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 8.3 | 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4.svg)

**Your movies and shows, on your own hardware.** A lightweight, self-hosted server for your own collection, made for a family: you invite people by email, they sign in with a code, and nobody needs an account with a third party. Built for modest hardware, direct playback and privacy.

Made by [MURAVIAN](https://muravian.com).

**Project page:** <https://personal-media.com/>

**Live demo:** <https://demo.personal-media.com/> (no sign-up; nothing can be changed)

> **Status:** early. Libraries are scanned, matched against TMDB and browsed with posters; there is a web player. Playback and Google Cast are in daily use on the maintainer's home setup; other browsers, televisions and Cast devices are still being tried.

[![Watch the 45-second demo on YouTube](docs/images/demo.jpg)](https://youtu.be/0VCh7bGQiHs)

![Home: the featured titles and the movies not watched yet](docs/images/home.jpg)

| The player | A title page | Inviting a person |
|---|---|---|
| ![The web player with a film, its subtitle on screen, and the choice of sound, subtitles and speed](docs/images/player.jpg) | ![The page of a movie with its poster, backdrop, details, and the like and dislike buttons](docs/images/title.jpg) | ![The invitation form: by email or a shareable link, with the libraries the person may watch](docs/images/invitations.jpg) |

<sub>The video and the screenshots show films by [Blender Studio](https://studio.blender.org/films/) (CC BY), with details and artwork from TMDB.</sub>

## Why this one

- **No account with anyone.** The server runs on your machine and depends on no central service. Members you invite sign in with a code sent to their email; there are no passwords to forget and nothing to create elsewhere.
- **Made for a household.** Invitations, access to chosen libraries or titles only, limits per member, and a page showing who watches what.
- **Light on hardware.** Direct Play first: the file goes to the player as it is. Video conversion exists but is off until you switch it on, so a small box or an old NAS is enough.
- **Your files stay yours.** The media folder is mounted read-only; no code path writes to it.
- **One container.** Web server, worker, scheduler and FFmpeg in one image, one SQLite file, a daily backup.

## Quick start

You need [Docker](https://docs.docker.com/get-docker/) and a folder with your movies and shows (the server only reads it). Nothing else is installed on the computer: FFmpeg and everything else are in the image.

Paste one line into a terminal.

Linux or macOS:

```bash
curl -fsSL https://personal-media.com/install.sh | bash
```

Windows (PowerShell, with Docker Desktop running):

```powershell
irm https://personal-media.com/install.ps1 | iex
```

The installer asks two things: where your media is, and whether phones, TVs and other computers on your network should reach the server. It writes `compose.yaml` and `.env` into the folder `pms` of your home folder, starts the server and prints a link. Open the link and follow the pages: they create the administrator, add your library, take an optional free TMDB token for posters and details, and explain what other devices need.

**To update**, paste the same line again. It asks nothing, keeps your settings and moves to the newest release; database migrations run at start, and a backup is made first when any are waiting.

For other devices the installer uses HTTPS with the server's own certificate authority, which each device has to trust once; not every TV can, and Google Cast needs a real domain ([details and limits](docs/DEPLOYMENT.md#https-on-the-home-network), [a domain](docs/DEPLOYMENT.md#https-in-the-image)). Answers can also be given in front (`curl -fsSL https://personal-media.com/install.sh | PMS_MEDIA_PATH=/srv/media PMS_LAN=yes bash`), and `PMS_DRY_RUN=1` shows what would happen without doing it ([Deployment](docs/DEPLOYMENT.md#the-published-image)).

### Manual installation

Without the installer: make a folder, save [compose.image.yaml](compose.image.yaml) in it as `compose.yaml`, and next to it a file `.env` with one line (on Windows with forward slashes, for example `D:/Movies`):

```
PMS_MEDIA_PATH=/path/to/your/media
```

Run `docker compose up -d`, then `docker compose logs pms`: after "PMS is ready" the log shows the link for the first sign-in. Open it at <http://localhost:7890> and follow the pages. To update: `docker compose pull && docker compose up -d`.

The image is published for every release ([releases](https://github.com/LogicFramework/Personal-Media-Server/releases)). A fixed version: `PMS_VERSION=0.1.0` in `.env`.

## Install from source

For the one-button update from the administration, or to build the image yourself. You need [Docker](https://docs.docker.com/get-docker/), Git and your media folder.

```bash
git clone https://github.com/LogicFramework/Personal-Media-Server.git personal-media-server
cd personal-media-server
```

Then run the installer for your system.

Windows:

```powershell
powershell -ExecutionPolicy Bypass -File .\install.ps1
```

Linux or macOS:

```bash
./install.sh
```

The script asks for the media folder and whether phones, TVs and other computers on your network should reach the server, picks free ports, starts it and prints the address and the link for the first sign-in. Then follow the pages in the browser, as above.

A backup is made every day, and before an upgrade changes the database. Everything else: [Deployment](docs/DEPLOYMENT.md#docker-installation).

### Update

In the folder you installed from:

```bash
git pull
./install.sh
```

On Windows run `install.ps1` instead of `./install.sh`. The script keeps your answers from `.env`, rebuilds the image and restarts the services; database migrations run at start, and a backup is made first when any are waiting. Your media, accounts, profiles and watch history stay as they are.

To roll back, check out the previous revision (`git checkout <revision>`), run the script again and restore the backup made before the upgrade ([Backups](docs/DEPLOYMENT.md#backups)).

## Apps

An **Android app** (phone, tablet, Google TV and Android head units) is being prepared for Google Play; it has no release yet. Apps talk to this server through `/api/v1`; the contract is in [docs/mobile-contract-v2.md](docs/mobile-contract-v2.md).

## Feedback

This is an early version and it gets better from what people tell us. If you tried it, a [trial report](https://github.com/LogicFramework/Personal-Media-Server/issues/new?template=trial_report.yml) takes a few minutes: what you installed on, whether the invitation worked for the person you invited, and where you watched. "It just worked" is useful too. Something broken: a [bug report](https://github.com/LogicFramework/Personal-Media-Server/issues/new?template=bug_report.yml); an idea: a [feature request](https://github.com/LogicFramework/Personal-Media-Server/issues/new?template=feature_request.yml). Never post tokens, passwords or private addresses; vulnerabilities go through the [security policy](.github/SECURITY.md).

## Development quick start

Requires Docker. Copy `.env.example` to `.env`, run `docker compose up -d --build --wait`, migrate with `docker compose exec -u www-data php php spark migrate --all`, create the first administrator, then open `http://localhost:7890`. Details: [Deployment](docs/DEPLOYMENT.md#docker-compose-development).

## Features

- Recursive, incremental scanning of several libraries; movies and shows recognized with GuessIt, with manual correction
- TMDB metadata, artwork and collections
- One personal identity per account (display name, avatar, preferences, progress and history); members join only by an administrator's invitation and sign in with an emailed code
- Search and filters, grid and list views
- Web player with audio and subtitle selection and subtitle search
- Direct Play first; remux when needed; video transcoding optional and off by default
- Google Cast to a TV (off by default; in daily use at the maintainer's home)
- Original media files are never modified

Sign-in needs HTTPS or `localhost`. To use phones and TVs, let the install script set up HTTPS for your network or give the server a domain ([Deployment](docs/DEPLOYMENT.md#https-in-the-image)).

## Stack

PHP 8.3 or 8.4 · CodeIgniter 4 · SQLite · Bootstrap 5 · vanilla JavaScript · Nginx · FFmpeg/FFprobe · GuessIt · TMDB API · Google Cast SDK. Docker for development and production.

## Documentation

| Document | Contents |
|---|---|
| [Requirements](docs/REQUIREMENTS.md) | Functional and non-functional requirements, open questions |
| [Architecture](docs/ARCHITECTURE.md) | Modules, processes, decisions, risks, licenses |
| [Database](docs/DATABASE.md) | Schema and relationships |
| [API](docs/API.md) | Endpoints |
| [Streaming](docs/STREAMING.md) | Playback modes, authorization, subtitles, Cast, proof of concept |
| [UI/UX](docs/UI-UX.md) | Screens and navigation |
| [Security](docs/SECURITY.md) | Authentication, authorization, privacy |
| [Deployment](docs/DEPLOYMENT.md) | Docker |
| [Roadmap](ROADMAP.md) · [Tasks](TASKS.md) · [Changelog](CHANGELOG.md) | Planning and history |

## Third-party notices

This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB. TMDB use is limited to non-commercial purposes. Dependency licenses are listed in [Architecture](docs/ARCHITECTURE.md#5-technology-and-licensing).

## License

[MIT](LICENSE). Third-party components keep their own licenses.

See [Contributing](CONTRIBUTING.md), the [Code of Conduct](CODE_OF_CONDUCT.md) and the [security policy](.github/SECURITY.md).
