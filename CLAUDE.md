# Personal Media Server — development instructions

Self-hosted movie and TV server: CodeIgniter 4 modular monolith on PHP 8.4 and PostgreSQL.

**Status:** architecture approved; Phase 1 proof of concept in progress on `poc/` branches. Independent, testable components may be built ahead (ROADMAP); phases close only through their gates. Do not implement Phase 9 unasked.

## Read before working on

| Topic | Document |
|---|---|
| What to build | `docs/REQUIREMENTS.md` |
| Modules, processes, ADRs, risks, licenses | `docs/ARCHITECTURE.md` |
| Schema | `docs/DATABASE.md` |
| Endpoints | `docs/API.md` |
| Playback, subtitles, Cast | `docs/STREAMING.md` |
| Interface | `docs/UI-UX.md` |
| Auth and privacy | `docs/SECURITY.md` |
| Optional external sources module (do not implement unasked) | `docs/EXTERNAL-SOURCES.md` |
| Docker and aaPanel | `docs/DEPLOYMENT.md` |
| Order of work | `ROADMAP.md`, `TASKS.md` |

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

- Follow CodeIgniter 4 conventions; modules and dependency direction as in ARCHITECTURE §3.
- SOLID, KISS, DRY, YAGNI. No new service or dependency without need, license check and an entry in the license table.
- PSR-12, `declare(strict_types=1)`, typed properties and returns. Thin controllers, logic in services.
- Vanilla JavaScript ES modules, Bootstrap 5, no build step, no CDNs (the Google Cast SDK is the only remote script).
- English code and documentation; all UI text through `lang()`.
- Tests are required for authorization, PIN, scanning safety, recognition mapping, playback decisions and progress rules. Database tests run on PostgreSQL.

## Workflow

- Work from `TASKS.md`; meet the acceptance criteria and check the task off.
- Update the affected document when behavior or a decision changes; add a `CHANGELOG.md` entry.
- Verify claims about Cast, TMDB, FFmpeg or aaPanel against current sources or a test; mark unproven assumptions **(validate)**.

## Commands

Setup is in `docs/DEPLOYMENT.md`. PHP and Composer run only in the container.

- Start: `docker compose up -d --build --wait`
- Test: `docker compose exec php vendor/bin/phpunit`
- Spark: `docker compose exec -u www-data php php spark <command>`
- Migrate: the same with `migrate --all`
- Stop: `docker compose down` (`-v` also deletes the development database)

No lint command yet (T2.2).
