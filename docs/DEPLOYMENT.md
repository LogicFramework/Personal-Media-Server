# Deployment

Docker Compose is for development. Production is a native aaPanel installation. The same code, migrations, environment variable names and Nginx include serve both. The development stack exists (TASKS T1.1), including the streamer, job worker and scheduler, and so do the [health check](#health-check) command and the [aaPanel templates](#aapanel-templates), which no real panel has run yet.

## Layout

```
app/  modules/  public/  tests/  writable/
compose.yaml  .env.example
docker/php/                          # development image
docker/nginx/                        # development server block and paths
deploy/nginx/                        # shared includes
deploy/backup/                       # backup and restore script, Compose services
tools/                               # requirements.txt, guessit_batch.py
deploy/aapanel/                      # Nginx, Supervisor and cron templates
```

## Configuration

Production uses the names below in `.env`. When passing them as real environment variables (as Compose does), replace dots with underscores: shells drop variables with dots in their names. Of the `pms.*` settings listed here, `pms.mediaRoots`, `pms.cachePath`, `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` (default `python3`; natively set it to the virtualenv's Python), `pms.scanIgnore` (comma-separated wildcards a scan leaves out, for example `*.part.*,extras/*`), `pms.tmdbToken`, `pms.subdlApiKey` and `pms.subtitlesPath` are read so far; stream limits are in `app/Config/Pms.php`.

| Variable | Meaning |
|---|---|
| `CI_ENVIRONMENT`, `app.baseURL`, `encryption.key` | CodeIgniter basics |
| `database.default.*` | PostgreSQL |
| `pms.mediaRoots` | Allow-listed roots as `key:/absolute/path` pairs |
| `pms.cachePath` | HLS, subtitle and artwork cache |
| `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` | Binaries |
| `pms.tmdbToken` | TMDB credential (the v3 "API Read Access Token") |
| `pms.subdlApiKey` | SubDL API key (free, from the account panel at subdl.com) for subtitle search; without it the *Find subtitles* control says it is not set up. The worker needs outbound HTTPS to `api.subdl.com` and `dl.subdl.com` |
| `pms.subtitlesPath` | Where downloaded subtitles are kept; default `writable/subtitles` (writable by the web and worker user, never below a media root). Part of what a backup should include if the subtitles matter; they can be fetched again |
| `metadata.language` | Metadata language, default `en-US` (MET-05) |
| `pms.castAppId` | Empty for the Default Media Receiver |

A production `.env` has at least the following. `pms.example.com` stands for your own host name: set it only in the server's `.env`, never in the repository.

```ini
CI_ENVIRONMENT = production
app.baseURL = 'https://pms.example.com/'

database.default.hostname = 127.0.0.1
database.default.database = pms
database.default.username = pms
database.default.password = ''
database.default.DBDriver = Postgre
database.default.port = 5432

pms.mediaRoots = 'main:/path/to/media'
pms.cachePath = '/path/to/cache'
```

`app.baseURL` must be the HTTPS address devices use, with the trailing slash. Add `encryption.key` with `php spark key:generate`.

## Nginx (shared)

| File | Context | Contents |
|---|---|---|
| `deploy/nginx/pms-http.conf` | `http` | Access log format with `/stream/` tokens redacted; HSTS and fallback policy variables |
| `deploy/nginx/pms.conf` | `server` | Front controller, `/stream/`, blocked files |
| `deploy/nginx/pms-headers.conf` | included | Noindex, security headers, HSTS over TLS, fallback Content Security Policy |
| `deploy/nginx/pms-internal.conf` | `location` | `internal`, CORS, MIME types and transfer settings for media and cache |

Each environment supplies `listen`, TLS, `root` (`public/`), the `pms_php` upstream, the access log and a paths file with one location per media root plus `/_cache/` (see `docker/nginx/`). Includes refer to `/etc/nginx/pms/`; place or link `deploy/nginx/` there. The error log is discarded for `/stream/` and internal locations because it would record playback tokens.

Static assets have no version in their addresses and there is no build step. Instead the shared includes send `Cache-Control: no-cache` for everything under `/assets/`: browsers keep their copy but ask each time, and Nginx answers `304` until the file changes, so scripts (ES module imports included) and styles are current right after a deployment. After updating the includes, run `nginx -t` and reload Nginx (in Docker `docker compose restart nginx`). A panel's own `expires` rule for `.js` and `.css` adds a second `Cache-Control` header beside ours; `no-cache` should still win, but remove such rules if the panel allows it **(validate under aaPanel)**.

## Docker (installation)

One image holds everything: PostgreSQL 18, PHP-FPM, Nginx, FFmpeg, GuessIt and the three background processes (worker, streamer, scheduler), run by one supervisor (`docker/aio/`). It is built on the machine that runs it, from a checkout of this repository, and not published: it contains FFmpeg ([license table](ARCHITECTURE.md#5-technology-and-licensing)).

```
git clone <repository> pms && cd pms
cp .env.example .env     # set PMS_MEDIA_PATH, and PMS_BASE_URL if devices reach the server by another address
docker compose -f compose.prod.yaml up -d --build
docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:user:create <name> --admin
```

Then open the address in `PMS_BASE_URL` (default `http://localhost:8080/`). The first start creates the database, runs the migrations and generates the database password and the encryption key; they are kept in the `data` volume (`/data/config/secrets.env`) and never printed. Nothing else has to be installed on the host.

| Setting (`.env`) | Meaning |
|---|---|
| `PMS_MEDIA_PATH` | **Required.** The folder with the movies and shows, mounted read-only at `/media/main` (add the library folder `/media/main` in the interface). |
| `PMS_BASE_URL` | The address devices use, with the trailing slash. Sign-in needs HTTPS (a browser also accepts `http://localhost`). |
| `PMS_HTTP_PORT`, `PMS_BIND` | Port (default 8080) and address it listens on (default `127.0.0.1`). Put a reverse proxy with HTTPS in front, or use `PMS_BIND=0.0.0.0` on a trusted network only. |
| `PMS_TMDB_TOKEN` | TMDB token for artwork and metadata. |
| `PMS_DB_HOST` and `PMS_DB_PORT`, `PMS_DB_NAME`, `PMS_DB_USER`, `PMS_DB_PASSWORD` | Optional: use an external PostgreSQL instead of the one inside (the database user must be allowed to create `pg_trgm` and `unaccent`, or an administrator creates them first). |
| `pms_*`, `metadata_*`, `activity_*` | Any other setting of this document, with underscores. |

Processes and logs: `docker compose -f compose.prod.yaml logs -f pms` shows every process. Check the installation with `docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:doctor`.

**The `data` volume is the whole state** (database, secrets, uploads, logs, cache). The backup script of the development stack does not cover this layout yet: until it does, stop the container (`docker compose -f compose.prod.yaml stop`, a clean shutdown of the database) and copy the volume, or run `pg_dump` from inside (`docker compose -f compose.prod.yaml exec -u postgres pms pg_dump -Fc pms`). **Keep `/data/config/secrets.env` with the dump**: without the encryption key, encrypted values cannot be read.

Update: `git pull`, then `docker compose -f compose.prod.yaml up -d --build`. The migrations run at every start. To roll back, restore the volume copy and the previous checkout.

**Upgrading PostgreSQL** to another major version is not automatic: dump, remove the data volume, start the new image, restore.

**Hardware acceleration** matters only when video transcoding is switched on. Intel and AMD: add `devices: ["/dev/dri:/dev/dri"]` to the service. NVIDIA: install the NVIDIA Container Toolkit and add the GPU reservation shown in the comment of `compose.prod.yaml`. Not tested **(validate)**.

Not tested yet: a real library, real playback and TMDB from inside this image **(validate)**; the check above ran on an empty media folder.

## Docker Compose (development)

Setup:

1. Copy `.env.example` to `.env` and set `PMS_DB_PASSWORD`.
2. Optionally set `PMS_HTTP_PORT` (default 8080) and `PMS_MEDIA_PATH`.
3. Run `docker compose up -d --build --wait`.
4. Run `docker compose exec -u www-data php php spark migrate --all`.
5. Create the first administrator: `docker compose exec -u www-data php php spark pms:user:create <name> --admin` (add `--password-stdin` and `-T` to pipe the password; without `--admin` the account is a member). Reset a password with `spark shield:user password -n <name>`, which shows the typed text.
6. Open `http://localhost:8080` and sign in.

Check the stack with `docker compose exec -u www-data php php spark pms:doctor` ([Health check](#health-check)).

Run spark as `www-data` so that log files stay writable by PHP-FPM. The `pms_test` database used by the tests is created with a new database volume; on an older volume create it once:

```
docker compose exec db psql -U pms -d pms -c "CREATE DATABASE pms_test OWNER pms;"
```

HLS trial: add `--mode remux` or `--mode audio` (and optionally `--audio <stream index>`) to `poc:grant`; `php spark poc:seek <id> [seconds]` shows the session state or restarts it elsewhere. After changing supervisor code run `docker compose restart streamer`.

The Compose project is named `pms`. A second checkout (for example a Git worktree) must set its own project name with `-p`, or its commands act on the containers of the first one.

Direct Play trial: `php spark poc:grant <path inside the media folder>` prints a playback URL, and `php spark poc:revoke <id>` withdraws it (any session, also those of accounts). Scanned files are played through `POST /api/v1/playback` ([API](API.md#playback)). Subtitles need a running worker, which reads the media and writes WebVTT into `pms.cachePath`; the `convert_subtitle` job can read a whole video file and take minutes.

| Service | Contents |
|---|---|
| `nginx` | Shared includes; bound to `127.0.0.1` until authentication and TLS exist |
| `php` | PHP 8.4 FPM (8.3 with `PMS_PHP_VERSION=8.3` in `.env`, then rebuild), Composer, FFmpeg, Python and GuessIt; runs `composer install` on start |
| `db` | PostgreSQL 18, named volume |
| `streamer` | Same image, runs `spark stream:supervise` as `www-data`; exactly one instance |
| `worker` | Same image, runs `spark jobs:work` as `www-data` ([Background jobs](#background-jobs)) |
| `scheduler` | Same image, runs `spark jobs:schedule` at the start of every minute as `www-data`; replaces cron |

- Media is mounted `:ro`. Without `PMS_MEDIA_PATH` it is an empty named volume. Keep a real media folder **outside** the repository, which is mounted writable.
- Dependencies, `writable/` and the cache are named volumes. Logs: `docker compose exec php ls writable/logs`.
- Casting cannot be tested against `localhost`; it needs a LAN hostname with a trusted certificate (see [STREAMING §9](STREAMING.md#9-google-cast)). On Windows, bind-mount speed and firewall rules differ from production; verify streaming and Cast on Linux.
- Do not publish the built images (FFmpeg licensing).

### Test database

Database tests run on SQLite (ADR-18) and wipe their file, `writable/pms-test.db` in the container; `compose.yaml` configures the connection. Until PostgreSQL leaves (T10.9) the same suite also runs on it: `docker compose run --rm -e database_tests_DBDriver=Postgre -e database_tests_database=pms_test php vendor/bin/phpunit` (the `pms_test` database is created with a new database volume; on an older volume create it as shown above). To run parts of the suite at the same time, give each its own file with `-e database_tests_database=/var/www/pms/writable/pms-shard-1.db`: two runs on one file wipe each other's tables.

```
docker compose exec php vendor/bin/phpunit
```

`docker compose exec php composer check` runs the tests together with the other CI checks ([Contributing](../CONTRIBUTING.md#checks)).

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

Accounts manage their libraries in the browser (account menu → *Libraries*). Put your media folder in `PMS_MEDIA_PATH` (Docker) or `pms.mediaRoots` (native); it appears in the folder picker as the root `main`. Administrators can use all of it and give other accounts parts of it under *Folder access*. After updating, run `php spark migrate --all`.

Libraries can also be managed with spark (as `www-data`). Those created this way belong to the server and only administrators see them:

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

### Metadata

With `pms.tmdbToken` set, a running worker looks up titles after each scan and downloads their artwork into `pms.cachePath/artwork`. Without it the catalog works as before.

```bash
php spark metadata:fetch [--retry]   # queue a lookup; --retry also repeats unmatched and failed titles
php spark metadata:review [--page N] # titles whose match waits for a decision
```

TMDB allows keeping its data for six months at most. The scheduled job refreshes it after `metadata.refreshAfterDays` (150) and deletes what it could not refresh after `metadata.expireAfterDays` (175, capped at 180); both need the worker and cron to run. Database backups contain TMDB data too: do not keep them, or restore them without starting the worker, longer than that **(validate)**.

The cache can be emptied: missing pictures are downloaded again within 15 minutes. The web server user needs read access to the files the worker writes there **(validate under aaPanel)**.

## aaPanel (production)

1. Install Nginx, PHP 8.3 or 8.4 and PostgreSQL (confirm the offered version) from aaPanel.
2. PHP extensions: intl, mbstring, iconv, pgsql, curl, fileinfo, gd, opcache; pcntl and posix for CLI.
3. Install FFmpeg (≥ 6.1 proposed) and Python ≥ 3.10; create a virtualenv and install `tools/requirements.txt`.
4. Create the database and a dedicated user. The migrations create the extensions `pg_trgm` and `unaccent`; both are trusted since PostgreSQL 13, so the database owner may. Where the server refuses, create them as the PostgreSQL superuser first.
5. Create the site with document root `public/`; adapt it with the [Nginx templates](#aapanel-templates); set up TLS (DNS-01).
6. Deploy code, `composer install --no-dev`, create `.env`, [allow the directories in `open_basedir`](#open_basedir), run `php spark migrate --all`, create the administrator (`php spark pms:user:create <name> --admin`). PHP needs Argon2 support.
7. Permissions: web user writes only `writable/` and the cache; **read-only** on media.
8. Run the two long-running commands, `stream:supervise` and `jobs:work`, under aaPanel's Supervisor (or systemd units) and add the per-minute cron entry for `jobs:schedule` ([Worker, streamer and scheduler](#worker-streamer-and-scheduler)).
9. Run `php spark pms:doctor` as the web user ([Health check](#health-check)).

### aaPanel templates

Files in `deploy/aapanel/`. **None has been used on a real panel (validate)**: how aaPanel lays out and rewrites its configuration, its paths, the socket and the user name `www` are assumptions. The Nginx files passed `nginx -t` (2026-12-05, `nginx:stable-alpine`) inside a hand-written imitation of a panel site, which proves their syntax and that they combine with such a block, not that a panel generates one.

| Template | Goes to |
|---|---|
| `nginx/pms-http.conf` | a file the panel includes in `http {}`: shared log format and the `pms_php` upstream |
| `nginx/pms-site.conf` | lines for the site's `server {}` block; its comments list the generated lines to remove |
| `nginx/pms-paths.conf` | `/etc/nginx/pms-env/pms-paths.conf`: your media roots and cache |
| `supervisor/pms-worker.ini`, `supervisor/pms-streamer.ini` | Supervisor programs |
| `cron/pms-crontab` | scheduler and nightly backup lines |

Link `/etc/nginx/pms` to the application's `deploy/nginx/` ([Nginx](#nginx-shared)). Copy the other files and change the copies: files inside the application are replaced by an update. Run `nginx -t` before reloading.

### Worker, streamer and scheduler

The native equivalent of the `worker`, `streamer` and `scheduler` services, in the templates above. The examples use PHP 8.4; with PHP 8.3 the aaPanel path is `/www/server/php/83/bin/php` **(validate)**.

- The scheduler's cron entry must run as the same user as the worker, so that log files stay writable.
- The PATH of the worker and streamer must find `ffmpeg`, `ffprobe` and `setpriv`, or set `pms.ffmpegPath`, `pms.ffprobePath` and `pms.setprivPath`; set `pms.pythonPath` to the virtualenv's Python.
- Run exactly one streamer. Restart both programs after every update.

### open_basedir

aaPanel is expected to restrict PHP-FPM to the site's own directories, probably through a `.user.ini` that its "anti cross-site attack" site option writes **(validate)**. PMS needs the web PHP to reach the application, the cache and every media root:

```ini
open_basedir=/www/wwwroot/pms/:/path/to/cache/:/path/to/media/:/tmp/
```

- PHP reads `public/.user.ini` for the site and caches it for five minutes (`user_ini.cache_ttl`); restart PHP-FPM to apply a change at once. The panel may protect the file against editing, and may set the restriction in its Nginx FastCGI settings or the PHP-FPM pool instead **(validate)**.
- A path outside the restriction is reported on the library pages ("PHP is not allowed to open this media root").
- `pms:doctor` checks the restriction of the command line PHP and of `public/.user.ini` (failure), and of a `.user.ini` in the application directory (warning, since PHP does not read it when the document root is `public/`). It cannot see PHP-FPM pool or Nginx settings.
- Symbolic links count where they lead: list the real directory.

### aaPanel points to verify on the real server

- `disable_functions` in the **CLI** configuration must allow `proc_open`, pcntl functions and `posix_kill`; FPM may keep them disabled.
- The stream supervisor expects util-linux `setpriv` with `--pdeathsig` ([STREAMING §5](STREAMING.md#5-hls-pipeline-remux-and-transcode)); a log warning at the first stream means it is not usable.
- `zend.exception_ignore_args = On` in the PHP configuration.
- [`open_basedir`](#open_basedir) allows the application, cache and media roots.
- The web user, worker user and media permissions line up.
- Panel updates or site regeneration do not overwrite the Nginx include.
- The panel adds no HSTS or other security header of its own to the site (each must appear once), and its static-file blocks do not use `add_header`, which would drop ours **(validate)**.
- PostgreSQL version and extension availability.
- Do not expose the aaPanel interface or PostgreSQL to untrusted networks.

## Optional external sources module (skeleton and fetcher only)

- Switched on only by `sources.enabled=true` in `.env` (in Docker `sources_enabled`); without it the module has no routes, jobs or requests. No extra service is required. It adds a second `jobs:work` process for its own queue: `php spark jobs:work --queue sources` (run it only while the module is on).
- Needs outbound HTTPS to the configured sources and AI provider.
- Downloads need a separate writable import root with its own Nginx internal location and a quota. Existing media roots stay read-only. Set `sources.downloadsEnabled=true` (Docker `sources_downloads_enabled`), `sources.importRoot` (an absolute path writable by the worker; add the same folder as a media root and to a library so the normal scan finds the files) and optionally `sources.stagingPath` (default `writable/sources/staging`, must be outside every media root), `maxDownloadBytes` (4 GiB), `downloadQuotaBytes` (50 GiB) and `minFreeBytes` (5 GiB). The import root must not lie inside or around another media root.
- A local Ollama instance, if used, is installed and run separately.

## Health check

`php spark pms:doctor` verifies PHP version and extensions, database and extensions, binaries and versions, GuessIt import, writable directories, media roots readable and not writable, free disk space, TMDB reachability, and running workers. The admin Health page shows the same results as last recorded by the job worker, which runs the check every hour and when an administrator asks (job `health_check`); PHP-FPM runs no program for it. Recorded results describe the worker's account and environment.

Each line is `OK`, `WARN`, `FAIL` or `SKIP`. The command exits non-zero if anything failed; warnings do not change the exit code. It changes nothing: permissions are asked, never tried, external programs run without a shell, and no token, password or key is printed.

```
docker compose exec -u www-data php php spark pms:doctor
```

**Run it as the account of PHP-FPM and the workers** (`www-data` in Docker; natively the web user): permissions are reported for the account that runs it, and as root they mean little. It sees the command line PHP and the site's `.user.ini` files, not the PHP-FPM or Nginx configuration, and runs with the environment of that shell, which can differ from the environment of the workers (`PATH` for example).

| Area | Fails | Warns |
|---|---|---|
| PHP | older than 8.3; a missing extension (list under [aaPanel](#aapanel-production)); `proc_open`, pcntl or `posix_kill` unavailable; no Argon2id | `zend.exception_ignore_args` off (as in the development image) |
| Database | no connection; tables missing; on PostgreSQL `pg_trgm` or `unaccent` not offered by the server | SQLite: journal mode other than WAL, less than 1 GiB (or less than twice the file) free next to the file; PostgreSQL: older than 18, an extension not created yet |
| Binaries | FFmpeg, FFprobe or Python cannot run; Python older than 3.10 | FFmpeg or FFprobe older than 6.1 or of unknown version; `setpriv` unusable or switched off |
| GuessIt | cannot be imported by `pms.pythonPath`; batch script missing | |
| Directories | `writable/{cache,logs,session,uploads}` or `pms.cachePath` missing, not writable or inside a media root | run as root |
| `open_basedir` | the command line PHP or `public/.user.ini` does not allow the application, cache or a media root | a `.user.ini` in the application directory does not ([`open_basedir`](#open_basedir)) |
| Media roots | none or an invalid entry; a root missing or unreadable; the root or one of its first 200 entries writable (deeper levels are not inspected) | |
| Disk space (`writable/` and `pms.cachePath`) | less than 1 GiB free | less than 5 GiB free, or the free space cannot be told |
| TMDB (only with `pms.tmdbToken`) | token rejected | no usable answer |
| Processes | no job worker alive (it touches `writable/worker.alive`, and a running job's heartbeat counts too); stream supervisor lock free; no scheduled job for longer than its interval plus 3 minutes | the last scheduled job is still waiting or running, so the scheduler cannot be judged |

Right after the first start, give the worker and scheduler about a minute. A worker is recognized by a file it touches every few seconds, so `writable/` has to be shared by every container or account that runs a worker and the web interface. The scheduler is recognized by the jobs it queued, so one that stopped moments ago still passes.

## Updates

Back up → fetch release → `composer install --no-dev` → `php spark migrate --all` → restart PHP-FPM, worker and streamer → doctor. Roll back by restoring code and the database dump.

## Backups

`deploy/backup/pms-backup.sh` does backup, verification and restore, in Docker and natively. PMS never backs up or touches media.

| Saved | Contents |
|---|---|
| `database.sqlite` | A consistent copy of the SQLite file made with `VACUUM INTO` while the application runs (it reads one snapshot of the write-ahead log): accounts, profiles, PIN hashes, settings, jobs, audit events and every later table. One self-contained file, checked with `PRAGMA integrity_check` and `foreign_key_check`. PostgreSQL installations (until T10.9) get `database.dump` instead (`pg_dump`, custom format) |
| `uploads.tar.gz` | `writable/uploads` (uploaded avatars and other files that cannot be rebuilt; anything new of that kind belongs there) |
| `config.tar.gz` | `.env` (including `encryption.key`), `compose.override.yaml` if present, and the files in `PMS_BACKUP_EXTRA_FILES` |
| `manifest.txt`, `SHA256SUMS` | Format, time, database engine and version, applied migrations, checksums |

Not saved: media, the HLS and subtitle cache, logs, downloaded artwork, application code (it comes from the release), and the rows of `ci_sessions` and `playback_sessions`, so a restore cannot revive a sign-in or playback grant that ended after the backup. Everyone signs in again. Other changes made after the backup are lost too, including password and PIN changes: the old ones apply again.

- Each backup is a directory `pms-<UTC time>` inside `PMS_BACKUP_PATH`. It appears under that name only when complete and checked. The newest 14 are kept (`PMS_BACKUP_KEEP`; 0 keeps all).
- The folder must exist. The script refuses one inside a media root (`pms.mediaRoots`, also through symlinks or another mount) or inside the application directory.
- **A backup is as secret as the server.** It is not encrypted. Directories and files are created for their owner only; keep the folder away from web roots, shares and repositories, and encrypt copies that leave the machine. Without `.env` a restored installation cannot decrypt values encrypted with the old `encryption.key`.
- Copy backups to another disk or machine; PMS does not do that.

The script picks the database from `database.default.DBDriver` in `.env` (or `PMS_DB_DRIVER=sqlite|postgres`). For SQLite it needs only `sh`, GNU tools and the PHP of the application (`PMS_PHP_BIN`, default `php`), and finds the file in `database.default.database` (a bare name lives in `writable/`; `PMS_SQLITE_PATH` overrides). A restore replaces the file with one rename: the old file and its `-wal`/`-shm` stay beside it as `<file>.before-restore-<time>`, so that the old log never meets the new file. It refuses while another process is writing and without `--replace` when the file has content. Stop PHP-FPM, the worker, the scheduler and the streamer first, then check that the web and worker account can write the restored file and its folder. `ci_sessions` and `playback_sessions` are emptied in the copy.

### Docker

Set `PMS_BACKUP_PATH` (in `.env` or the shell) to an existing folder outside the repository and the media folder. The extra Compose file adds one-off `backup` and `restore` services based on the database image. Use the same `-p` project name as for the stack, if any.

```
docker compose -f compose.yaml -f deploy/backup/compose.backup.yaml run --rm backup
docker compose -f compose.yaml -f deploy/backup/compose.backup.yaml run --rm backup verify /backup/pms-<time>
```

For a SQLite installation use the services `backup-sqlite` and `restore-sqlite` instead of `backup` and `restore` (they need no database container; `PMS_SQLITE_PATH` defaults to `/pms/app/writable/pms.db` inside the container).

Restore (first stop everything that uses the database):

```
docker compose stop nginx php streamer worker scheduler
docker compose -f compose.yaml -f deploy/backup/compose.backup.yaml run --rm restore /backup/pms-<time> --yes --replace
docker compose up -d --wait
docker compose exec -u www-data php php spark migrate --all
```

- On a new machine, first take `.env` out of `config.tar.gz` (`tar -xzf config.tar.gz` in a private folder), place it in the repository root, then `docker compose up -d --wait db php` to create the database and volumes. `--replace` is not needed for an empty database.
- Docker Desktop **creates** a missing `PMS_BACKUP_PATH` folder instead of failing, so check the spelling: a new path under the media folder would leave an empty directory there (the script still writes nothing into it). Linux Docker Engine should refuse a missing folder **(validate)**.
- On Windows the owner-only file modes do not restrict other Windows users; restrict the folder itself.
- The services protect the media root `main`. A media root added only in `compose.override.yaml` must also be added to `pms_mediaRoots` and mounted in `compose.backup.yaml`.

### Native (aaPanel)

Not yet run on a server **(validate)**. Needs `sh`, GNU coreutils and tar, and `pg_dump`, `pg_restore` and `psql` at least as new as the server; if they are not on `PATH`, set `PMS_PG_BIN` (aaPanel probably uses `/www/server/pgsql/bin`). The database settings and media roots are read from `.env`.

Create the folder once, then add a nightly cron or aaPanel scheduled task for `root` (also in `deploy/aapanel/cron/pms-crontab`):

```
install -d -m 700 /www/backup/pms
PMS_BACKUP_PATH=/www/backup/pms PMS_BACKUP_EXTRA_FILES=/path/to/pms-paths.conf sh /www/wwwroot/pms/deploy/backup/pms-backup.sh backup
```

List in `PMS_BACKUP_EXTRA_FILES` (colon separated) the hand-written files outside the application: the Nginx site configuration and media paths file, supervisor or systemd units. Make sure a failed run is noticed; the script exits non-zero.

Restore: stop the site (PHP-FPM), worker, scheduler and streamer, then

```
sh /www/wwwroot/pms/deploy/backup/pms-backup.sh restore /www/backup/pms/pms-<time> --yes --replace
php spark migrate --all
```

For a new server: install as in [aaPanel](#aapanel-production) up to the empty database and its extensions, deploy the code, take `.env` and the other files out of `config.tar.gz` and put them in place by hand (the script never overwrites configuration), restore, migrate, start. Run the restore as `root` or the web user, and check that the web user owns `writable/uploads`.

### What restore does

1. Checks the files and checksums. Checksums detect damage, not deliberate changes: restore only backups you trust.
2. Refuses without `--yes`, while other connections to the database exist, or on a non-empty database without `--replace`.
3. Loads the database in one transaction; `--replace` first drops the application's objects in `public` (extensions stay). On any error nothing changes.
4. Puts the saved uploads in place and keeps the former ones as `writable/uploads.before-restore-<time>`; delete that directory after checking.

To roll back a failed update, check out the code the backup was made with (see the migrations in `manifest.txt`), then restore with `--replace`.

### Rehearsals

| Date | Environment | Result |
|---|---|---|
| 2026-12-05 | Docker Desktop 29.10.1 on Windows, PostgreSQL 18.7 | Backup, `down -v`, restore into new volumes: all table contents equal except the omitted sessions; uploaded test file identical and writable by the web user; sign-in and PIN profile selection work. `--replace` over changed data: equal again. Unprivileged database owner: backup and restore work. Forced error after the drops: rolled back, data and uploads unchanged. Refused: running stack, missing `--replace` or `--yes`, damaged copy, folder under the media or repository folder (also with different letter case). Native-style run reading a quoted `.env`: backup works |
| 2026-12-06 | Docker Desktop on Windows, PostgreSQL 18 | With the search extensions, `public.pms_fold` and its indexes, on the 20,000-file benchmark data: restore with `--replace`, into an empty database, and into an empty database of an unprivileged owner; search works afterwards |
| — | aaPanel server | Open |

The uploaded file was placed by hand: avatar upload does not exist yet. The data set was tiny, so timing says nothing about a real library.

## Capacity notes

16 GB is ample for PMS; the limits are CPU and disk. Starting points (tune after the proof of concept): PHP-FPM `max_children` 20, PostgreSQL `shared_buffers` 1 GB, one job worker, stream limits from [STREAMING §5](STREAMING.md#5-hls-pipeline-remux-and-transcode). Place the cache on a disk with enough free space for the configured cap.

### Browsing speed (NFR-04)

Measured 2026-12-06 with `tools/seed_benchmark.sql`: 20,000 files (8,000 movies, 400 shows with 12,000 episodes), genres, 75,600 credits, and one profile with progress on 5,000 titles, 20,000 history rows and 840 favorites and watchlist entries. Docker Desktop on a Windows development PC, PostgreSQL 18, `CI_ENVIRONMENT=production`, signed-in requests through Nginx on the same machine, median of 15:

| Page | Median | Slowest seen |
|---|---|---|
| Home | 169 ms | 186 ms |
| Movie list: plain, filtered, searched, every sort, list view, page 100 | 64–136 ms | 175 ms |
| Show list, the same | 59–105 ms | 150 ms |
| *Surprise me* | 107–134 ms | 172 ms |
| Search | 41–192 ms (192 ms for a two-letter text) | 232 ms |
| Movie and show pages | 27–33 ms | 52 ms |
| My List, History | 36–107 ms | 149 ms |

The code ran from a Linux volume. With the repository bind-mounted from Windows, as `compose.yaml` does for development, the same pages took about 0.4 to 0.7 s, nearly all of it reading PHP files across the mount; that figure says nothing about a server. Not measured: the target server, whose processor is weaker **(validate)**, and several people browsing at once. Lists filtered or sorted by watch state, and the home page, grow with the size of one profile's history.

## Continuous integration

Linux runner with PHP 8.3 and 8.4 (tests; the quality checks run once), PostgreSQL, FFmpeg and Python: tests, static analysis, coding standard, dependency audit.
