# Contributing

This is a personal project in early development. Issues are welcome; please open one before starting a larger change.

## Setup

Follow [Deployment](docs/DEPLOYMENT.md#docker-compose-development). PHP and Composer run only in the container.

```sh
docker compose up -d --build --wait
docker compose exec php composer check
```

## Checks

CI runs the same checks on every pull request. `composer check` runs all of them; run one at a time with:

| Command (after `docker compose exec php`) | Check |
|---|---|
| `composer cs` | PSR-12 with PHP_CodeSniffer (`phpcs.xml.dist`); view templates are not checked |
| `composer analyse` | PHPStan level 5 (`phpstan.neon.dist`) |
| `composer audit` | Known vulnerabilities in the locked Composer packages |
| `composer test` | PHPUnit; wipes the `pms_test` database |

The player scripts have unit tests that CI runs as a separate step. They need Node.js 22 or newer on the machine (the PHP container has none) and no packages: `node --test tests/js/*.test.mjs`.

Findings that existed when the checks were introduced are listed per file in `phpcs.xml.dist` and in `phpstan-baseline.neon`. Fix new findings instead of adding to either; when you clean up a listed file, remove its entries.

## Non-negotiable rules

1. Never modify, rename, move or delete original media files. No code path writes under a media root.
2. Direct Play first. Video transcoding stays disabled by default.
3. PHP-FPM never runs external processes; only CLI workers do, using argument arrays, never a shell.
4. Every route requires authentication unless explicitly listed; media is served only through playback grants.
5. No secrets, tokens, PINs or media in the repository or logs.
6. Schema changes only through migrations.
7. A missing or empty media folder must never delete catalog or watch data.
8. PMS is installed with Docker only (`compose.prod.yaml`); there is no native installation target. Keep the development stack and the all-in-one image behaving the same.
9. External pages and AI output are untrusted data: never execute it, never circumvent a source's access restrictions. The only possible write of media is a new file in the dedicated import root of the optional `Sources` module.

## Conventions

- Follow CodeIgniter 4 conventions; modules and dependency direction as in [Architecture](docs/ARCHITECTURE.md).
- SOLID, KISS, DRY, YAGNI. A new service or dependency needs a stated need, a license check and an entry in the license table.
- PSR-12, `declare(strict_types=1)`, typed properties and returns. Thin controllers, logic in services.
- Vanilla JavaScript ES modules, Bootstrap 5, no build step, no CDNs (the Google Cast SDK is the only remote script).
- English code and documentation; all UI text goes through `lang()`.
- Tests are required for behavior changes, and in particular for authorization, PIN, scanning safety, recognition mapping, playback decisions and progress rules. Database tests run on SQLite.
- Work from [Tasks](TASKS.md). Update the affected document and add a `CHANGELOG.md` entry.

## Pull requests

Branch from `main`, keep each pull request focused and fill in the template. Contributions are licensed under the [MIT License](LICENSE).

Participation is governed by the [Code of Conduct](CODE_OF_CONDUCT.md).
