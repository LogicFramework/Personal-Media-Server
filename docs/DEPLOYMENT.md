# Deployment

Docker Compose is for development. Production is a native aaPanel installation. The same code, migrations, environment variable names and Nginx include serve both. The development stack exists (TASKS T1.1); the aaPanel templates, worker, streamer and doctor command do not yet.

## Layout

```
app/  public/  tests/  writable/     # modules/ arrives in Phase 2
compose.yaml  .env.example
docker/php/                          # development image
docker/nginx/                        # development server block and paths
deploy/nginx/                        # shared includes
tools/requirements.txt               # guessit_batch.py arrives in Phase 3
deploy/aapanel/                      # planned: supervisor and cron templates
```

## Configuration

Production uses the names below in `.env`. When passing them as real environment variables (as Compose does), replace dots with underscores: shells drop variables with dots in their names. The `pms.*` settings are not read by any code yet.

| Variable | Meaning |
|---|---|
| `CI_ENVIRONMENT`, `app.baseURL`, `encryption.key` | CodeIgniter basics |
| `database.default.*` | PostgreSQL |
| `pms.mediaRoots` | Allow-listed roots as `key:/absolute/path` pairs |
| `pms.cachePath` | HLS and subtitle cache |
| `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` | Binaries |
| `pms.tmdbToken` | TMDB credential |
| `pms.castAppId` | Empty for the Default Media Receiver |

## Nginx (shared)

| File | Context | Contents |
|---|---|---|
| `deploy/nginx/pms-http.conf` | `http` | Access log format with `/stream/` tokens redacted |
| `deploy/nginx/pms.conf` | `server` | Front controller, noindex and security headers, blocked files |
| `deploy/nginx/pms-internal.conf` | `location` | `internal`, MIME types and transfer settings for media and cache |

Each environment supplies `listen`, TLS, `root` (`public/`), the `pms_php` upstream, the access log and a paths file with one location per media root plus `/_cache/` (see `docker/nginx/`). Nginx error logs still contain full request URIs; T1.4 must deal with that for `/stream/`.

## Docker Compose (development)

Setup:

1. Copy `.env.example` to `.env` and set `PMS_DB_PASSWORD`.
2. Optionally set `PMS_HTTP_PORT` (default 8080) and `PMS_MEDIA_PATH`.
3. Run `docker compose up -d --build --wait`.
4. Open `http://localhost:8080`.

| Service | Contents |
|---|---|
| `nginx` | Shared includes; bound to `127.0.0.1` until authentication and TLS exist |
| `php` | PHP 8.4 FPM, Composer, FFmpeg, Python and GuessIt; runs `composer install` on start |
| `db` | PostgreSQL 18, named volume |
| `worker`, `streamer` | Planned: same image, added when their commands exist |

- Media is mounted `:ro`. Without `PMS_MEDIA_PATH` it is an empty named volume. Keep a real media folder **outside** the repository, which is mounted writable.
- Dependencies, `writable/` and the cache are named volumes. Logs: `docker compose exec php ls writable/logs`.
- Casting cannot be tested against `localhost`; it needs a LAN hostname with a trusted certificate (see [STREAMING §9](STREAMING.md#9-google-cast)). On Windows, bind-mount speed and firewall rules differ from production; verify streaming and Cast on Linux.
- Do not publish the built images (FFmpeg licensing).

## aaPanel (production)

1. Install Nginx, PHP 8.4 and PostgreSQL (confirm the offered version) from aaPanel.
2. PHP extensions: intl, mbstring, pgsql, curl, fileinfo, gd, opcache; pcntl and posix for CLI.
3. Install FFmpeg (≥ 6.1 proposed) and Python ≥ 3.10; create a virtualenv and install `tools/requirements.txt`.
4. Create the database and a dedicated user; create `pg_trgm` and `unaccent`.
5. Create the site with document root `public/`; include `pms.conf`; set up TLS (DNS-01).
6. Deploy code, `composer install --no-dev`, create `.env`, run `php spark migrate --all`, create the administrator.
7. Permissions: web user writes only `writable/` and the cache; **read-only** on media.
8. Run the two long-running commands under aaPanel's Supervisor (or systemd units) and add the per-minute cron entry.
9. Run `php spark pms:doctor`.

### aaPanel points to verify on the real server

- `disable_functions` in the **CLI** configuration must allow `proc_open` and pcntl functions; FPM may keep them disabled.
- `open_basedir` (and the site's `.user.ini`) must include the application, cache and media roots where PHP checks files.
- The web user, worker user and media permissions line up.
- Panel updates or site regeneration do not overwrite the Nginx include.
- PostgreSQL version and extension availability.
- Do not expose the aaPanel interface or PostgreSQL to untrusted networks.

## Health check

`php spark pms:doctor` verifies PHP version and extensions, database and extensions, binaries and versions, GuessIt import, writable directories, media roots readable and not writable, TMDB reachability, and running workers. The admin Health page shows the same results as recorded by the worker.

## Updates

Back up → fetch release → `composer install --no-dev` → `php spark migrate --all` → restart PHP-FPM, worker and streamer → doctor. Roll back by restoring code and the database dump.

## Backups

Nightly `pg_dump`, `.env` (stored securely) and uploaded avatars. Cache and downloaded artwork can be rebuilt. Test a restore before 1.0. PMS never backs up or touches media.

## Capacity notes

16 GB is ample for PMS; the limits are CPU and disk. Starting points (tune after the proof of concept): PHP-FPM `max_children` 20, PostgreSQL `shared_buffers` 1 GB, one job worker, stream limits from [STREAMING §5](STREAMING.md#5-hls-pipeline-remux-and-transcode). Place the cache on a disk with enough free space for the configured cap.

## Continuous integration

Linux runner with PHP 8.4, PostgreSQL, FFmpeg and Python: tests, static analysis, coding standard, dependency audit.
