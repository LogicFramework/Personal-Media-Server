# Personal Media Server

[![CI](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/ci.yml/badge.svg)](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 8.3 | 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4.svg)

A lightweight, self-hosted application for organizing and streaming a personal movie and TV show collection. Built for modest hardware, direct playback and privacy.

**Project page:** <https://logicframework.github.io/Personal-Media-Server/> · **Android app:** [Personal-Media-Android](https://github.com/LogicFramework/Personal-Media-Android)

> **Status:** early. Libraries are scanned, matched against TMDB and browsed with posters; there is a web player. Playback and casting are still being proven on real devices.

## Install

You need [Docker](https://docs.docker.com/get-docker/), Git and a folder with your movies and shows (PMS only reads it).

Get the code:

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

The script asks for the media folder and whether phones, TVs and other computers on your network should reach the server, picks free ports, starts it and prints the address and a setup code. For other devices it uses HTTPS with the server's own certificate authority, which each device has to trust once; not every TV can ([details and limits](docs/DEPLOYMENT.md#https-on-the-home-network)). In the browser:

1. Create the administrator with the setup code.
2. Add a library: pick the folder, give it a name. It is scanned right away and then once a day.
3. Optionally paste your free TMDB token for posters and details (*Admin → Setup*).

A backup is made every day, and before an upgrade changes the database. Everything else: [Deployment](docs/DEPLOYMENT.md#docker-installation).

## Update

In the folder you installed from:

```bash
git pull
./install.sh
```

On Windows run `install.ps1` instead of `./install.sh`. The script keeps your answers from `.env`, rebuilds the image and restarts the services; database migrations run at start, and a backup is made first when any are waiting. Your media, accounts, profiles and watch history stay as they are.

To roll back, check out the previous revision (`git checkout <revision>`), run the script again and restore the backup made before the upgrade ([Backups](docs/DEPLOYMENT.md#backups)).

## Apps

The **[Android app](https://github.com/LogicFramework/Personal-Media-Android)** (phone, tablet, Google TV and Android head units) talks to this server through `/api/v1`; its contract is in [docs/mobile-contract-v2.md](docs/mobile-contract-v2.md). It is early too: there is no published release yet, so you build it from source with the steps in its README.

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
