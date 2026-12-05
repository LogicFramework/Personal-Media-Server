# Deployment

Docker Compose is for development. Production is a native aaPanel installation. The same code, migrations, environment variable names and Nginx include serve both. The development stack exists (TASKS T1.1), including the streamer, job worker and scheduler; the aaPanel templates and doctor command do not yet.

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

Production uses the names below in `.env`. When passing them as real environment variables (as Compose does), replace dots with underscores: shells drop variables with dots in their names. Of the `pms.*` settings listed here, `pms.mediaRoots`, `pms.cachePath`, `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` (default `python3`; natively set it to the virtualenv's Python), `pms.scanIgnore` (comma-separated wildcards a scan leaves out, for example `*.part.*,extras/*`) and `pms.tmdbToken` are read so far; stream limits are in `app/Config/Pms.php`.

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
| `deploy/nginx/pms-http.conf` | `http` | Access log format with `/stream/` tokens redacted; HSTS and fallback policy variables |
| `deploy/nginx/pms.conf` | `server` | Front controller, `/stream/`, blocked files |
| `deploy/nginx/pms-headers.conf` | included | Noindex, security headers, HSTS over TLS, fallback Content Security Policy |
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
| `worker` | Same image, runs `spark jobs:work` as `www-data` ([Background jobs](#background-jobs)) |
| `scheduler` | Same image, runs `spark jobs:schedule` at the start of every minute as `www-data`; replaces cron |

- Media is mounted `:ro`. Without `PMS_MEDIA_PATH` it is an empty named volume. Keep a real media folder **outside** the repository, which is mounted writable.
- Dependencies, `writable/` and the cache are named volumes. Logs: `docker compose exec php ls writable/logs`.
- Casting cannot be tested against `localhost`; it needs a LAN hostname with a trusted certificate (see [STREAMING §9](STREAMING.md#9-google-cast)). On Windows, bind-mount speed and firewall rules differ from production; verify streaming and Cast on Linux.
- Do not publish the built images (FFmpeg licensing).

### Test database

Database tests run on PostgreSQL and wipe their database, `pms_test` (see above for older volumes). `compose.yaml` configures the connection:

```
docker compose exec php vendor/bin/phpunit
```

### Background jobs

The `worker` and `scheduler` services run the queue. The image holds the tools jobs call (FFprobe, FFmpeg, Python with GuessIt), and media stays mounted read-only.

- Until `php spark migrate --all` has run, both log database errors: the worker exits and is restarted by Compose, and the scheduler tries again the next minute. After the first migration the worker can take up to a minute to come back; `docker compose restart worker` skips the wait.
- The worker loads code and configuration when it starts. After changing code or configuration that jobs use, run `docker compose restart worker`. The scheduler starts a new process each minute and needs no restart.
- Follow them with `docker compose logs -f worker scheduler`.
- One worker runs by default. More are safe (`docker compose up -d --scale worker=2 --wait`).
- To serve another queue or drain it once, run a second worker by hand: `docker compose exec -u www-data php php spark jobs:work --queue <name> --stop-when-empty`.

How the commands behave, in Docker and natively:

- `jobs:work` serves the queue `default`; `--queue a,b` selects others. `--stop-when-empty`, `--max-jobs` and `--sleep` are optional.
- On SIGTERM, SIGINT, SIGQUIT or SIGHUP the worker finishes the current job, or takes it back to the queue if the handler supports that, and exits. Give it time before killing it (Compose allows 60 s); a killed job is recovered after 300 s.
- A worker exits with an error when the database goes away. The process manager must restart it.
- `jobs:schedule` runs once a minute. It also recovers stale jobs and prunes old ones.
- Both need the `pcntl` extension for clean shutdown (Linux).

### Libraries

There is no administration page yet; libraries are managed with spark (as `www-data`):

```
php spark library:create "Movies" movies --every 360
php spark library:add-folder <library id> <root key> [path below the root]
php spark library:scan <library id> [--full] [--accept-empty]
php spark library:list
php spark library:purge-missing <library id>
php spark library:remove-folder <folder id> [--delete-entries]
php spark library:delete <library id> [--delete-entries]
```

`library:scan` only queues: a `jobs:work` process runs it, and `jobs:schedule` queues the `--every` scans. A folder that is unavailable or suddenly empty changes nothing; use `--accept-empty` only after deliberately emptying it. These commands never change media files.

## aaPanel (production)

1. Install Nginx, PHP 8.4 and PostgreSQL (confirm the offered version) from aaPanel.
2. PHP extensions: intl, mbstring, iconv, pgsql, curl, fileinfo, gd, opcache; pcntl and posix for CLI.
3. Install FFmpeg (≥ 6.1 proposed) and Python ≥ 3.10; create a virtualenv and install `tools/requirements.txt`.
4. Create the database and a dedicated user; create `pg_trgm` and `unaccent`.
5. Create the site with document root `public/`; include `pms.conf`; set up TLS (DNS-01).
6. Deploy code, `composer install --no-dev`, create `.env`, run `php spark migrate --all`, create the administrator (`php spark pms:user:create <name> --admin`). PHP needs Argon2 support.
7. Permissions: web user writes only `writable/` and the cache; **read-only** on media.
8. Run the two long-running commands, `stream:supervise` and `jobs:work`, under aaPanel's Supervisor (or systemd units) and add the per-minute cron entry for `jobs:schedule` ([Worker and scheduler](#worker-and-scheduler)).
9. Run `php spark pms:doctor`.

### Worker and scheduler

The native equivalent of the `worker` and `scheduler` services. Paths, the user name `www` and the way aaPanel stores these entries are assumptions **(validate)**.

Supervisor program for the worker:

```ini
[program:pms-worker]
command=/www/server/php/84/bin/php spark jobs:work
directory=/www/wwwroot/pms
user=www
numprocs=1
autostart=true
autorestart=true
; Keep retrying while PostgreSQL is unavailable instead of giving up.
startsecs=5
startretries=1000
stopsignal=TERM
; Time to finish or hand back the job in hand.
stopwaitsecs=60
```

Cron entry for the scheduler, once a minute. It must run as the same user as the worker, so that log files stay writable; in root's crontab:

```
* * * * * su -s /bin/sh www -c 'cd /www/wwwroot/pms && /www/server/php/84/bin/php spark jobs:schedule' >/dev/null 2>&1
```

The worker's PATH must find `ffmpeg` and `ffprobe`, or set `pms.ffmpegPath` and `pms.ffprobePath`; set `pms.pythonPath` to the virtualenv's Python. Restart the program after every update.

### aaPanel points to verify on the real server

- `disable_functions` in the **CLI** configuration must allow `proc_open`, pcntl functions and `posix_kill`; FPM may keep them disabled.
- The stream supervisor expects util-linux `setpriv` with `--pdeathsig` ([STREAMING §5](STREAMING.md#5-hls-pipeline-remux-and-transcode)); a log warning at the first stream means it is not usable.
- `zend.exception_ignore_args = On` in the PHP configuration.
- `open_basedir` (and the site's `.user.ini`) must include the application, cache and media roots where PHP checks files.
- The web user, worker user and media permissions line up.
- Panel updates or site regeneration do not overwrite the Nginx include.
- The panel adds no HSTS or other security header of its own to the site (each must appear once), and its static-file blocks do not use `add_header`, which would drop ours **(validate)**.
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
