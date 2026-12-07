# Personal Media Server

[![CI](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/ci.yml/badge.svg)](https://github.com/LogicFramework/Personal-Media-Server/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
![PHP 8.3 | 8.4](https://img.shields.io/badge/PHP-8.3%20%7C%208.4-777BB4.svg)

A lightweight, self-hosted media server for your own movie and TV show collection, built with PHP 8, CodeIgniter 4 and PostgreSQL. A small, privacy-first alternative to Plex and Jellyfin for modest hardware: it scans your library, identifies titles with TMDB, and streams them to the browser with Direct Play first. Your original files are never modified.

> **Status:** proof of concept, not yet released. Scanning, TMDB matching, browsing, search, profiles, the web player with watch progress, and the administration pages work; Google Cast is still planned. Expect breaking changes.

## Development quick start

Requires Docker. Copy `.env.example` to `.env`, set `PMS_DB_PASSWORD`, run `docker compose up -d --build --wait`, migrate with `docker compose exec -u www-data php php spark migrate --all`, create the first administrator, then open `http://localhost:8080`. Details: [Deployment](docs/DEPLOYMENT.md#docker-compose-development).

## Features

Implemented today are scanning, recognition, TMDB metadata, browsing and search, accounts and profiles, the web player with audio and subtitle menus, watch progress, the job queue and administration (English and Romanian). Google Cast and the external sources module are planned; see the [Roadmap](ROADMAP.md).

- Recursive, incremental scanning of multiple library folders
- Movie, show, season and episode recognition (GuessIt) with manual correction
- TMDB metadata and artwork
- Profiles with avatars and PINs; per-profile progress, history, favorites and watchlists
- Fast search, filtering, compact list and grid views
- Web player with audio and subtitle selection; Google Cast to Google TV
- Direct Play first; remux when needed; video transcoding off by default
- Original media files are never modified
- Optional, disabled by default (planned after 1.0): external source discovery, followed shows and downloads from authorized sources

## Stack

PHP 8.3 or 8.4 · CodeIgniter 4 · PostgreSQL · Bootstrap 5 · vanilla JavaScript · Nginx · FFmpeg/FFprobe · GuessIt · TMDB API · Google Cast SDK. Docker Compose for development, aaPanel for production.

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
| [Deployment](docs/DEPLOYMENT.md) | Docker and aaPanel |
| [External sources](docs/EXTERNAL-SOURCES.md) | Optional discovery and tracking module (designed, not built) |
| [Roadmap](ROADMAP.md) · [Tasks](TASKS.md) · [Changelog](CHANGELOG.md) | Planning and history |

## Third-party notices

This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB. TMDB use is limited to non-commercial purposes. Dependency licenses are listed in [Architecture](docs/ARCHITECTURE.md#5-technology-and-licensing).

## License

[MIT](LICENSE). Third-party components keep their own licenses.

See [Contributing](CONTRIBUTING.md), the [Code of Conduct](CODE_OF_CONDUCT.md) and the [security policy](.github/SECURITY.md).
