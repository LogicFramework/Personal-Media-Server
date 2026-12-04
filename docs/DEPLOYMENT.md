# Deployment

Docker Compose is for development. Production is a native aaPanel installation. The same code, migrations, environment variable names and Nginx include serve both. The development stack exists (TASKS T1.1); the aaPanel templates, worker, streamer and doctor command do not yet.

## Layout

```
app/  modules/  public/  tests/  writable/
compose.yaml  .env.example
docker/php/                          # development image
docker/nginx/                        # development server block and paths
deploy/nginx/                        # shared includes
tools/                               # requirements.txt, guessit_batch.py
deploy/aapanel/                      # planned: supervisor and cron templates
```

## Configuration

Production uses the names below in `.env`. When passing them as real environment variables (as Compose does), replace dots with underscores: shells drop variables with dots in their names. Of the `pms.*` settings listed here, `pms.mediaRoots`, `pms.cachePath`, `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` (default `python3`; natively set it to the virtualenv's Python) and `pms.tmdbToken` are read so far; stream limits are in `app/Config/Pms.php`.

| Variable | Meaning |
|---|---|
| `CI_ENVIRONMENT`, `app.baseURL`, `encryption.key` | CodeIgniter basics |
| `database.default.*` | PostgreSQL |
| `pms.mediaRoots` | Allow-listed roots as `key:/absolute/path` pairs |
| `pms.cachePath` | HLS and subtitle cache |
| `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` | Binaries |
| `pms.tmdbToken` | TMDB credential (the v3 "API Read Access Token") |
| `metadata.language` | Metadata language, default `en-US` (MET-05) |
| `pms.castAppId` | Empty for the Default Media Receiver |

## Nginx (shared)

| File | Context | Contents |
|---|---|---|
| `deploy/nginx/pms-http.conf` | `http` | Access log format with `/stream/` tokens redacted |
| `deploy/nginx/pms.conf` | `server` | Front controller, `/stream/`, blocked files |
| `deploy/nginx/pms-headers.conf` | included | Noindex and security headers |
| `deploy/nginx/pms-internal.conf` | `location` | `internal`, CORS, MIME types and transfer settings for media and cache |

Each environment supplies `listen`, TLS, `root` (`public/`), the `pms_php` upstream, the access log and a paths file with one location per media root plus `/_cache/` (see `docker/nginx/`). Includes refer to `/etc/nginx/pms/`; place or link `deploy/nginx/` there. The error log is discarded for `/stream/` and internal locations because it would record playback tokens.

## Docker Compose (development)

Setup:

1. Copy `.env.example` to `.env` and set `PMS_DB_PASSWORD`.
2. Optionally set `PMS_HTTP_PORT` (default 8080) and `PMS_MEDIA_PATH`.
3. Run `docker compose up -d --build --wait`.
4. Run `docker compose exec -u www-data php php spark migrate --all`.
5. Create the first administrator: `docker compose exec -u www-data php php spark pms:user:create <name> --admin` (add `--password-stdin` and `-T` to pipe the password; without `--admin` the account is a member). Reset a password with `spark shield:user password -n <name>`, which shows the typed text.
6. Open `http://localhost:8080` and sign in.

Run spark as `www-data` so that log files stay writable by PHP-FPM. The `pms_test` database used by the tests is created with a new database volume; on an older volume create it once:

```
docker compose exec db psql -U pms -d pms -c "CREATE DATABASE pms_test OWNER pms;"
```

HLS trial: add `--mode remux` or `--mode audio` (and optionally `--audio <stream index>`) to `poc:grant`; `php spark poc:seek <id> [seconds]` shows the session state or restarts it elsewhere. After changing supervisor code run `docker compose restart streamer`.

The Compose project is named `pms`. A second checkout (for example a Git worktree) must set its own project name with `-p`, or its commands act on the containers of the first one.

Direct Play trial: `php spark poc:grant <path inside the media folder>` prints a playback URL, and `php spark poc:revoke <id>` withdraws it.

| Service | Contents |
|---|---|
| `nginx` | Shared includes; bound to `127.0.0.1` until authentication and TLS exist |
| `php` | PHP 8.4 FPM, Composer, FFmpeg, Python and GuessIt; runs `composer install` on start |
| `db` | PostgreSQL 18, named volume |
| `streamer` | Same image, runs `spark stream:supervise` as `www-data`; exactly one instance |
| `worker` | Planned: same image, added when its commands exist |

- Media is mounted `:ro`. Without `PMS_MEDIA_PATH` it is an empty named volume. Keep a real media folder **outside** the repository, which is mounted writable.
- Dependencies, `writable/` and the cache are named volumes. Logs: `docker compose exec php ls writable/logs`.
- Casting cannot be tested against `localhost`; it needs a LAN hostname with a trusted certificate (see [STREAMING §9](STREAMING.md#9-google-cast)). On Windows, bind-mount speed and firewall rules differ from production; verify streaming and Cast on Linux.
- Do not publish the built images (FFmpeg licensing).

### Test database

Database tests run on PostgreSQL and wipe their database. Until `compose.yaml` provides it, create `compose.override.yaml` (ignored by Git, read automatically by Compose):

```yaml
services:
  php:
    environment:
      database_tests_hostname: db
      database_tests_database: pms_test
      database_tests_username: pms
      database_tests_password: ${PMS_DB_PASSWORD}
      database_tests_DBDriver: Postgre
      database_tests_DBPrefix: ""
      database_tests_port: 5432
      database_tests_charset: utf8
```

Then recreate the containers and create the database once:

```
docker compose up -d --wait
docker compose exec db psql -U pms -d pms -c "CREATE DATABASE pms_test OWNER pms;"
docker compose exec php vendor/bin/phpunit
```

### Background jobs

There is no `worker` service yet. After `php spark migrate --all`, run the commands by hand:

```
docker compose exec -u www-data php php spark jobs:work
docker compose exec -u www-data php php spark jobs:schedule
```

- `jobs:work` serves the queue `default`; `--queue a,b` selects others. `--stop-when-empty`, `--max-jobs` and `--sleep` are optional.
- On SIGTERM, SIGINT, SIGQUIT or SIGHUP the worker finishes the current job, or takes it back to the queue if the handler supports that, and exits. Give it time before killing it; a killed job is recovered after 300 s.
- A worker exits with an error when the database goes away. The process manager must restart it.
- `jobs:schedule` belongs in cron, once a minute. It also recovers stale jobs and prunes old ones.
- Both need the `pcntl` extension for clean shutdown (Linux).

## aaPanel (production)

1. Install Nginx, PHP 8.4 and PostgreSQL (confirm the offered version) from aaPanel.
2. PHP extensions: intl, mbstring, iconv, pgsql, curl, fileinfo, gd, opcache; pcntl and posix for CLI.
3. Install FFmpeg (≥ 6.1 proposed) and Python ≥ 3.10; create a virtualenv and install `tools/requirements.txt`.
4. Create the database and a dedicated user; create `pg_trgm` and `unaccent`.
5. Create the site with document root `public/`; include `pms.conf`; set up TLS (DNS-01).
6. Deploy code, `composer install --no-dev`, create `.env`, run `php spark migrate --all`, create the administrator (`php spark pms:user:create <name> --admin`). PHP needs Argon2 support.
7. Permissions: web user writes only `writable/` and the cache; **read-only** on media.
8. Run the two long-running commands under aaPanel's Supervisor (or systemd units) and add the per-minute cron entry.
9. Run `php spark pms:doctor`.

### aaPanel points to verify on the real server

- `disable_functions` in the **CLI** configuration must allow `proc_open` and pcntl functions; FPM may keep them disabled.
- `zend.exception_ignore_args = On` in the PHP configuration.
- `open_basedir` (and the site's `.user.ini`) must include the application, cache and media roots where PHP checks files.
- The web user, worker user and media permissions line up.
- Panel updates or site regeneration do not overwrite the Nginx include.
- PostgreSQL version and extension availability.
- Do not expose the aaPanel interface or PostgreSQL to untrusted networks.

## Optional external sources module (not implemented)

- Disabled unless switched on; no extra service is required. It adds a second `jobs:work` process for its own queue.
- Needs outbound HTTPS to the configured sources and AI provider.
- Downloads need a separate writable import root with its own Nginx internal location and a quota. Existing media roots stay read-only.
- A local Ollama instance, if used, is installed and run separately.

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
