# Personal Media Server

[![CI](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/ci.yml/badge.svg)](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 8.3 | 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4.svg)

**Your movies and shows, on your own hardware.** A lightweight, self-hosted server for your own collection, made for a family: you invite people by email, they sign in with a code, and nobody needs an account with a third party. Built for modest hardware, direct playback and privacy.

Made by [MURAVIAN](https://muravian.com).

**Project page:** <https://logicframework.github.io/Personal-Media-Server/> · **Android app:** [Personal-Media-Android](https://github.com/LogicFramework/Personal-Media-Android)

> **Status:** early. Libraries are scanned, matched against TMDB and browsed with posters; there is a web player. Playback and casting are still being proven on real devices.

<!-- Screenshots: add three or four to docs/images/ (home, a title page, the invitation page, the web player), made with
     freely licensed films (for example the Blender Foundation's), and show them here:
     ![Home](docs/images/home.png) -->

## Why this one

- **No account with anyone.** The server runs on your machine and depends on no central service. Members you invite sign in with a code sent to their email; there are no passwords to forget and nothing to create elsewhere.
- **Made for a household.** Invitations, access to chosen libraries or titles only, limits per member, and a page showing who watches what.
- **Light on hardware.** Direct Play first: the file goes to the player as it is. Video conversion exists but is off until you switch it on, so a small box or an old NAS is enough.
- **Your files stay yours.** The media folder is mounted read-only; no code path writes to it.
- **One container.** Web server, worker, scheduler and FFmpeg in one image, one SQLite file, a daily backup.

### Compared with Plex and Jellyfin

Both are far more mature and have many more apps. This is an early project with a narrower aim; the table is meant to help you pick, and corrections are welcome.

| | Personal Media Server | Jellyfin | Plex |
|---|---|---|---|
| Account with a third party | No | No | Yes (a Plex account) |
| How members sign in | Invitation, then an emailed code | Username and password the administrator creates | Plex accounts |
| Source | Open, MIT | Open, GPL | Closed; some features paid |
| Apps for phones and TVs | Browser and Google Cast; Android app in progress | Many platforms | Many platforms |
| Video conversion (transcoding) | Optional, off by default | Yes | Yes |
| Music, live TV, recording, photos | No | Music and live TV | Yes |
| Install | One Docker image | Docker, packages and more | Packages and Docker |

Choose this if you want a small, private server for the people you invite and can live with a browser, Chromecast and Android for now. Choose Jellyfin or Plex if you need apps for every television, music, or live TV today.

## Quick start

You need [Docker](https://docs.docker.com/get-docker/) and a folder with your movies and shows (the server only reads it). Nothing else is installed on the computer: FFmpeg and everything else are in the image.

1. Make a folder for the server, and in it a file called `compose.yaml` with the contents of [compose.image.yaml](compose.image.yaml), and a file called `.env` with one line:

   ```
   PMS_MEDIA_PATH=/path/to/your/media
   ```

   On Windows write the path with forward slashes, for example `D:/Movies`.

2. Start it and ask for the code for the first sign-in:

   ```bash
   docker compose up -d
   docker compose exec -u www-data pms pms-spark pms:setup:code
   ```

3. Open <http://localhost:7890>, create the administrator with that code, add a library (pick the folder, give it a name; it is scanned right away and then once a day), and optionally paste your free TMDB token for posters and details (*Admin → Setup*).

To update: `docker compose pull && docker compose up -d`. Database migrations run at start, and a backup is made first when any are waiting.

The image is published for every release ([releases](https://github.com/LogicFramework/Personal-Media-Server/releases)). A fixed version: `PMS_VERSION=0.1.0` in `.env`.

Phones, TVs and other computers need HTTPS: the installer below sets it up for your home network, or give the server a domain ([Deployment](docs/DEPLOYMENT.md#https-in-the-image)).

## Install from source

For HTTPS on your home network, the one-button update, or to build the image yourself. You need [Docker](https://docs.docker.com/get-docker/), Git and your media folder.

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

The script asks for the media folder and whether phones, TVs and other computers on your network should reach the server, picks free ports, starts it and prints the address and a setup code. For other devices it uses HTTPS with the server's own certificate authority, which each device has to trust once; not every TV can ([details and limits](docs/DEPLOYMENT.md#https-on-the-home-network)). Then continue with step 3 above.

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

The **[Android app](https://github.com/LogicFramework/Personal-Media-Android)** (phone, tablet, Google TV and Android head units) talks to this server through `/api/v1`; its contract is in [docs/mobile-contract-v2.md](docs/mobile-contract-v2.md). It is early too: there is no published release yet, so you build it from source with the steps in its README.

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
- Google Cast to a TV (off by default, not yet tested on a device)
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
