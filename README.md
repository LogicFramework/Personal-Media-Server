# Personal Media Server

A lightweight, self-hosted application for organizing and streaming a personal movie and TV show collection. Built for modest hardware, direct playback and privacy.

> **Status:** proof of concept in progress. There is a development environment but no usable features yet.

## Development quick start

Requires Docker. Copy `.env.example` to `.env`, set `PMS_DB_PASSWORD`, run `docker compose up -d --build --wait` and open `http://localhost:8080`. Details: [Deployment](docs/DEPLOYMENT.md#docker-compose-development).

## Planned features

- Recursive, incremental scanning of multiple library folders
- Movie, show, season and episode recognition (GuessIt) with manual correction
- TMDB metadata and artwork
- Profiles with avatars and PINs; per-profile progress, history, favorites and watchlists
- Fast search, filtering, compact list and grid views
- Web player with audio and subtitle selection; Google Cast to Google TV
- Direct Play first; remux when needed; video transcoding off by default
- Original media files are never modified

## Stack

PHP 8.4 · CodeIgniter 4 · PostgreSQL · Bootstrap 5 · vanilla JavaScript · Nginx · FFmpeg/FFprobe · GuessIt · TMDB API · Google Cast SDK. Docker Compose for development, aaPanel for production.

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
| [Roadmap](ROADMAP.md) · [Tasks](TASKS.md) · [Changelog](CHANGELOG.md) | Planning and history |

## Third-party notices

This product uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB. TMDB use is limited to non-commercial purposes. Dependency licenses are listed in [Architecture](docs/ARCHITECTURE.md#5-technology-and-licensing).

## License

Not yet decided (see Q-13). No license is granted at this stage.
