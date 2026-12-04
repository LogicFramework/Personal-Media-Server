# Deployment

Docker Compose is for development. Production is a native aaPanel installation. The same code, migrations, environment variable names and Nginx include serve both. Files described here are created in Phase 1; none exist yet.

## Planned layout

```
app/  modules/  public/  tests/  writable/
tools/guessit_batch.py      tools/requirements.txt
docker/                     compose.yaml
deploy/nginx/pms.conf       # shared include
deploy/aapanel/             # supervisor and cron templates
.env.example
```

## Configuration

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

`deploy/nginx/pms.conf` defines:

- front controller with `public/` as the only web root;
- `internal` locations: `/_media/<root key>/` per media root and `/_cache/`;
- noindex and security headers;
- token redaction in the access log for `/stream/`;
- correct MIME types for `m3u8`, `m4s`, `mp4`, `vtt`;
- `sendfile`, and no gzip or buffering for media.

Media roots are the only per-environment part and live in a separate small include.

## Docker Compose (development)

| Service | Contents |
|---|---|
| `nginx` | Shared include, TLS for LAN testing |
| `php` | PHP 8.4 FPM with required extensions, Composer |
| `worker` | Same image: FFmpeg, Python and GuessIt; `spark jobs:work`, scheduler |
| `streamer` | Same image; `spark stream:supervise` |
| `db` | PostgreSQL 18, named volume |

- Media mounted `:ro`; cache is a shared volume.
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
