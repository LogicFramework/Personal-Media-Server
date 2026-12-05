# Contributing

This is a personal project in early development. Issues are welcome; please open one before starting a larger change.

## Setup

Follow [Deployment](docs/DEPLOYMENT.md#docker-compose-development). PHP and Composer run only in the container.

```sh
docker compose up -d --build --wait
docker compose exec php vendor/bin/phpunit
```

## Non-negotiable rules

1. Never modify, rename, move or delete original media files. No code path writes under a media root.
2. Direct Play first. Video transcoding stays disabled by default.
3. PHP-FPM never runs external processes; only CLI workers do, using argument arrays, never a shell.
4. Every route requires authentication unless explicitly listed; media is served only through playback grants.
5. No secrets, tokens, PINs or media in the repository or logs.
6. Schema changes only through migrations.
7. A missing or empty media folder must never delete catalog or watch data.
8. Anything that works in Docker must work natively under aaPanel.
9. External pages and AI output are untrusted data: never execute it, never circumvent a source's access restrictions. The only possible write of media is a new file in the dedicated import root of the optional `Sources` module.

## Conventions

- Follow CodeIgniter 4 conventions; modules and dependency direction as in [Architecture](docs/ARCHITECTURE.md).
- SOLID, KISS, DRY, YAGNI. A new service or dependency needs a stated need, a license check and an entry in the license table.
- PSR-12, `declare(strict_types=1)`, typed properties and returns. Thin controllers, logic in services.
- Vanilla JavaScript ES modules, Bootstrap 5, no build step, no CDNs (the Google Cast SDK is the only remote script).
- English code and documentation; all UI text goes through `lang()`.
- Tests are required for behavior changes, and in particular for authorization, PIN, scanning safety, recognition mapping, playback decisions and progress rules. Database tests run on PostgreSQL.
- Work from [Tasks](TASKS.md). Update the affected document and add a `CHANGELOG.md` entry.

## Pull requests

Branch from `main`, keep each pull request focused and fill in the template. Contributions are licensed under the [MIT License](LICENSE).

Participation is governed by the [Code of Conduct](CODE_OF_CONDUCT.md).
