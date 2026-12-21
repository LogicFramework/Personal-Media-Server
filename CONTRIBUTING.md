# Contributing

This is a personal project in early development. Issues are welcome; please open one before starting a larger change.

## Setup

Follow [Deployment](docs/DEPLOYMENT.md#docker-compose-development). PHP and Composer run only in the container.

```sh
docker compose up -d --build --wait
docker compose exec php composer check
```

## Checks

CI runs the same checks when a version is released, not on every push or pull request; run them yourself before you push. CI can also be started by hand: *Actions* → *CI* → *Run workflow*, or `gh workflow run ci.yml --ref main`. `composer check` runs all of them; run one at a time with:

| Command (after `docker compose exec php`) | Check |
|---|---|
| `composer cs` | PSR-12 with PHP_CodeSniffer (`phpcs.xml.dist`); view templates are not checked |
| `composer analyse` | PHPStan level 5 (`phpstan.neon.dist`) |
| `composer audit` | Known vulnerabilities in the locked Composer packages |
| `composer test` | PHPUnit on a throwaway SQLite file |

The player scripts have unit tests that CI runs as a separate step. They need Node.js 22 or newer on the machine (the PHP container has none) and no packages: `node --test tests/js/*.test.mjs`.

Findings that existed when the checks were introduced are listed per file in `phpcs.xml.dist` and in `phpstan-baseline.neon`. Fix new findings instead of adding to either; when you clean up a listed file, remove its entries.

## Releases

Versions follow [Semantic Versioning](https://semver.org/) and the only source of a version is a Git tag `vMAJOR.MINOR.PATCH` (for example `v0.1.0`). Until `v1.0.0` (ROADMAP phase 8) the minor number rises for new features and for breaking changes, the patch number for fixes only; a suffix such as `-rc.1` marks a candidate.

1. Every change adds a line to *Unreleased* in `CHANGELOG.md`, as today. A change that needs a migration or breaks an address, a setting or a file format says so in bold.
2. Before cutting a release, open *Unreleased* with a short `### Highlights` list: what a user notices, one line each, in plain words. It heads the release text people see in their GitHub feed.
3. On a clean `main` whose checks pass (`composer check` and the player scripts, or a CI run started by hand), run `tools/release/prepare.sh 0.1.0`. It moves *Unreleased* under `## [0.1.0] - date`, commits only `CHANGELOG.md` and creates the annotated tag. It refuses a branch other than `main`, a `main` that differs from `origin/main`, an existing tag and an empty release. It never pushes.
4. Publish with `git push origin main v0.1.0`. The *Release* workflow first runs all of CI on the tagged commit and stops there if a check fails: nothing is published, and the fix goes out as the next patch version. Then it checks that the tag is a Semantic Version on `main`, and publishes the GitHub release with that section of the changelog as its text (a pre-release for `0.x` and for suffixes).

A tag is never moved or deleted once pushed: fix forward with the next patch version. `tools/release/notes.sh 0.1.0` prints the text a release would get.

## Non-negotiable rules

1. Never modify, rename, move or delete original media files. No code path writes under a media root.
2. Direct Play first. Video transcoding stays disabled by default.
3. PHP-FPM never runs external processes; only CLI workers do, using argument arrays, never a shell.
4. Every route requires authentication unless explicitly listed; media is served only through playback grants.
5. No secrets, tokens, PINs or media in the repository or logs.
6. Schema changes only through migrations.
7. A missing or empty media folder must never delete catalog or watch data.
8. PMS is installed with Docker only (`compose.prod.yaml`); there is no native installation target. Keep the development stack and the all-in-one image behaving the same.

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
