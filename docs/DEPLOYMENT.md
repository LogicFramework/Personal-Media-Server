# Deployment

Production runs in Docker: one all-in-one image started with `compose.prod.yaml` ([Docker (installation)](#docker-installation)). `compose.yaml` is the development stack. Both use the same code, migrations, environment variable names and Nginx includes. aaPanel and other native installations were dropped on 2026-12-09 (the owner moved production to Docker); the project no longer ships or tests templates for them.

## Layout

```
app/  modules/  public/  tests/  writable/
compose.yaml  .env.example
docker/php/                          # development image
docker/nginx/                        # development server block and paths
deploy/nginx/                        # shared includes
deploy/backup/                       # backup and restore script, Compose services
tools/                               # requirements.txt, guessit_batch.py
```

## Configuration

The names below are CodeIgniter's. In the production image, `.env` is handed to the container (`env_file`) and the `pms.*`, `metadata.*` and `activity.*` settings may be written with dots or underscores (`pms.subdlApiKey` or `pms_subdlApiKey`; with both, the dotted one wins). Real environment variables (a Compose `environment:` list, `docker run -e`) need underscores: shells drop variables with dots in their names. Of the `pms.*` settings listed here, `pms.mediaRoots`, `pms.cachePath`, `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` (default `python3`; natively set it to the virtualenv's Python), `pms.scanIgnore` (comma-separated wildcards a scan leaves out, for example `*.part.*,extras/*`), `pms.readNfo` (default `true`; `false` stops scans reading the `.nfo` files of Kodi, Jellyfin and the like, REC-08), `pms.tmdbToken`, `pms.subdlApiKey` and `pms.subtitlesPath` are read so far; stream limits are in `app/Config/Pms.php`.

| Variable | Meaning |
|---|---|
| `CI_ENVIRONMENT`, `app.baseURL`, `encryption.key` | CodeIgniter basics |
| `database.default.database` | The SQLite file: a bare name lives in `writable/` (default `pms.db`), an absolute path is used as it is. Keep it on a local disk, not a network share (SQLite needs working file locks) |
| `pms.mediaRoots` | Allow-listed roots as `key:/absolute/path` pairs |
| `pms.cachePath` | HLS, subtitle and artwork cache |
| `pms.ffmpegPath`, `pms.ffprobePath`, `pms.pythonPath` | Binaries |
| `pms.tmdbToken` | TMDB credential (the v3 "API Read Access Token") |
| `pms.subdlApiKey` | SubDL API key (free, from the account panel at subdl.com) for subtitle search; without it the *Find subtitles* control says it is not set up. The worker needs outbound HTTPS to `api.subdl.com` and `dl.subdl.com` |
| `pms.subsroApiKey` | Subs.ro API key (from the account page at subs.ro/utilizator/api) for subtitle search, mostly Romanian; used beside SubDL when both are set. The worker needs outbound HTTPS to `api.subs.ro` |
| `pms.subtitlesPath` | Where downloaded subtitles are kept; default `writable/subtitles` (writable by the web and worker user, never below a media root). Saved by [backups](#backups) |
| `metadata.language` | Metadata language, default `en-US` (MET-05) |
| `metadata.ratingCountry` | Country whose content ratings are kept (ISO 3166-1, such as `RO`; PRO-05). Empty (default): the region of `metadata.language`, otherwise `US`. Where TMDB has no rating for it, the United States' is used |
| `pms.castEnabled` | `true` offers Google Cast; default off. Also in *Admin → Settings*, which wins ([STREAMING §9](STREAMING.md#9-google-cast)) |
| `pms.castDevice` | `chromecast_google_tv` (default) or `google_tv_streamer`: what casts are prepared for |
| `pms.castPrivateCertificate` | `true` when the certificate comes from an authority only your devices trust; the image sets it for `PMS_TLS_INTERNAL` |

A production `.env` has at least the following. `pms.example.com` stands for your own host name: set it only in the server's `.env`, never in the repository.

```ini
CI_ENVIRONMENT = production
app.baseURL = 'https://pms.example.com/'

database.default.database = '/path/to/pms.db'

pms.mediaRoots = 'main:/path/to/media'
pms.cachePath = '/path/to/cache'
```

`app.baseURL` must be the HTTPS address devices use, with the trailing slash. Add `encryption.key` with `php spark key:generate`. Apps and televisions need it for pictures: their picture addresses (`/artwork/…`) are signed with it, and without a key the API gives them none. The all-in-one image generates it on the first start. A new key ends the addresses given out before.

## Nginx (shared)

| File | Context | Contents |
|---|---|---|
| `deploy/nginx/pms-http.conf` | `http` | Access log format with `/stream/` tokens and `/artwork/` addresses redacted; CORS, HSTS and fallback policy variables |
| `deploy/nginx/pms.conf` | `server` | Front controller, `/stream/`, `/artwork/`, blocked files |
| `deploy/nginx/pms-headers.conf` | included | Noindex, security headers, HSTS over TLS, fallback Content Security Policy |
| `deploy/nginx/pms-internal.conf` | `location` | `internal`, CORS, MIME types and transfer settings for media and cache |

Each environment supplies `listen`, TLS, `root` (`public/`), the `pms_php` upstream, the access log and a paths file with one location per media root plus `/_cache/` (see `docker/nginx/`). Includes refer to `/etc/nginx/pms/`; place or link `deploy/nginx/` there. The error log is discarded for `/stream/`, `/artwork/` and internal locations because it would record playback tokens and signed picture addresses.

Scripts and stylesheets carry a version in their path and there is no build step: pages ask for `/assets/v1766327400/js/app.js` (`asset()` in `app/Common.php`), where the number is the time the newest file under `public/assets/js/` and `public/assets/css/` changed, and the shared includes serve `/assets/js/app.js` for it. A module's imports are relative, so they carry the same version, and every deployment that writes the files anew gives every page new addresses. A CDN or proxy in front cannot keep an older file under them: Cloudflare, for one, replaces `no-cache` with its own browser cache time (four hours by default), which once left the *Home* slider running an older script against a newer page. Versioned files are sent with `Cache-Control: public, max-age=31536000, immutable`; everything else under `/assets/` with `no-cache`, so browsers ask each time and Nginx answers `304` until the file changes (behind Cloudflare, only with *Browser Cache TTL* set to *Respect Existing Headers*). After updating the includes, run `nginx -t` and reload Nginx (in Docker `docker compose restart nginx`).

## Docker (installation)

One image holds everything: PHP-FPM, Nginx, FFmpeg, GuessIt and the three background processes (worker, streamer, scheduler), run by one supervisor (`docker/aio/`). It is built on the machine that runs it, from a checkout of this repository, and not published: it contains FFmpeg ([license table](ARCHITECTURE.md#5-technology-and-licensing)).

```
git clone <repository> pms && cd pms
./install.sh                                                  # Linux and macOS
powershell -ExecutionPolicy Bypass -File .\install.ps1        # Windows
```

The script asks for the media folder and whether other devices on the network should reach the server ([HTTPS on the home network](#https-on-the-home-network)), writes both to `.env` with free ports (from 7890 and 8443), runs `docker compose -f compose.prod.yaml up -d --build --wait` and prints the setup code, then ends every run (first install or update) with a framed block: the access and administration address, the version (on an update, from which to which), whether other devices can reach it, the command for the next update, and the warnings and failures of `pms:doctor --brief`. It keeps what `.env` already says, so running it again updates the installation. By hand: copy `.env.example` to `.env`, set `PMS_MEDIA_PATH`, run that `up` command, then `docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:setup:code`.

Then open the address in `PMS_BASE_URL` (default `http://localhost:7890/`). The first start creates the database file (`/data/db/pms.db`), runs the migrations and generates the encryption key; it is kept in the `data` volume (`/data/config/secrets.env`) and never printed. Nothing else has to be installed on the host.

| Setting (`.env`) | Meaning |
|---|---|
| `PMS_MEDIA_PATH` | **Required.** The folder with the movies and shows, mounted read-only at `/media/main` (add the library folder `/media/main` in the interface). |
| `PMS_MEDIA_PATH_2`, `_3`, `_4` | Optional further folders, also read-only ([More media folders](#more-media-folders)). |
| `PMS_BASE_URL` | The address devices use, with the trailing slash. Sign-in needs HTTPS (a browser also accepts `http://localhost`). |
| `PMS_HTTP_PORT`, `PMS_HTTPS_PORT`, `PMS_BIND` | Ports (default 7890 and 8443) and address they listen on (default `127.0.0.1`: this computer only). Other devices need HTTPS, because sign-in cookies are `Secure`: see [HTTPS on the home network](#https-on-the-home-network), [HTTPS in the image](#https-in-the-image), or put a reverse proxy with HTTPS in front. |
| `PMS_TLS_DOMAIN`, `PMS_TLS_INTERNAL`, `PMS_TLS_EMAIL`, `PMS_TLS_CERT`, `PMS_TLS_KEY` | HTTPS from the image itself, below. |
| `PMS_TMDB_TOKEN` | TMDB token. Optional: it can be typed on *Admin → Setup*, which stores it encrypted; one set here wins. |
| `PMS_BACKUP_PATH`, `PMS_BACKUP_KEEP` | Where the daily backups go (default: the `backups` volume) and how many are kept (14). |
| `PMS_SKIP_UPGRADE_BACKUP` | `true` upgrades without the backup that is otherwise made before migrations. |
| `PMS_UPDATER` | `on` lets `install.sh` add the cron line of the one-button update without asking, `off` never adds it; written when the question is answered. Read from `.env`. |
| `PMS_SKIP_CI_CHECK` | `true` makes `install.sh` install a revision even when its checks failed on GitHub. Read from `.env`. |
| `pms.*`, `metadata.*`, `activity.*` (or with underscores) | Any other setting of this document. |

Other dotted names in `.env` (`app.baseURL`, `database.*`, `encryption.key`, `cookie.*`) belong to development or native setups: the image removes them, so they cannot replace its database, address or key. `CI_ENVIRONMENT` is always `production`. A value with `$` must be in single quotes. `env_file` with `required: false` needs Docker Compose 2.24 or newer.

### The published image

Every release (a `vX.Y.Z` tag, see `.github/workflows/release.yml`) publishes the same image that `compose.prod.yaml` builds to `ghcr.io/logicframework/personal-media-server`, for `linux/amd64` and `linux/arm64`, tagged `X.Y.Z`, `X.Y` and (without a suffix such as `-rc.1`) `latest`. `compose.image.yaml` runs it without a clone. This path has no one-button update (that needs the host script and a checkout, [Updates](#updates)); the check for a newer version still runs.

**The installer** (`site/install.sh`, `site/install.ps1`, served by the project site) is the README's quick start:

```
curl -fsSL https://personal-media.com/install.sh | bash          # Linux, macOS
irm https://personal-media.com/install.ps1 | iex                 # Windows PowerShell
```

- It uses the folder `pms` in the home folder (`PMS_DIR` for another) and writes only there: `compose.yaml` (the `compose.image.yaml` of the release) and `.env` (mode 600). It adds no cron line and no service.
- It asks for the media folder and whether other devices on the network should reach the server ([HTTPS on the home network](#https-on-the-home-network)); over SSH the proposed answer is yes, but the network is never let in without an answer. Answers given in front win over what `.env` says: `PMS_MEDIA_PATH`, `PMS_LAN=yes|no`, `PMS_TLS_DOMAIN`. Without a terminal nothing is asked, and a missing media folder is an error.
- It installs the newest release, pre-releases included (every `0.*` release is one), or the one in `PMS_VERSION`, and writes that number to `.env`, so that the image and the Compose file always match. Releases older than the first one with the setup link are refused.
- Running it again is the update: it asks nothing, pulls the image of the new release first and only then replaces `compose.yaml` (after checking the download) and its own keys in `.env`; every other line of `.env`, comments included, stays as it was written. If the image cannot be pulled, nothing is changed. Your own changes (a graphics device, another mount) belong in `compose.override.yaml` next to it, which Compose reads by itself and the installer never touches.
- If a `pms-server` Compose project already runs from another folder (installed from source, or by hand), it stops and names that folder: both Compose files share the project and volume names, so it never takes an installation over.
- It ends with the address, or on a server without an account the setup link ([Security](SECURITY.md)); the pages after it (`/welcome`) add a library, take the TMDB token and explain other devices.
- `PMS_DRY_RUN=1` prints the `.env` and the commands and does nothing.

By hand: save `compose.image.yaml` as `compose.yaml` next to a `.env` with `PMS_MEDIA_PATH`, run `docker compose up -d`, and open the link that `docker compose logs pms` shows after "PMS is ready". Update with `docker compose pull && docker compose up -d`.

The package is private until its visibility is set to public once under the repository's *Packages* settings on GitHub. The arm64 build runs under emulation in the release workflow and has not been tried on a device **(validate)**.

### HTTPS on the home network

By default the server is reachable only from the computer it runs on. For phones, TVs and other computers answer yes in the install script, or set in `.env` and run `docker compose -f compose.prod.yaml up -d`:

```ini
PMS_BIND=0.0.0.0
PMS_TLS_INTERNAL=true
PMS_TLS_DOMAIN=192.168.1.10        # this computer: IPv4 address, or a name such as nas.local
PMS_HTTPS_PORT=443                 # or another free port; the address then ends in :8443, for example
```

Give the computer a fixed address (a DHCP reservation in the router): the certificate and `PMS_BASE_URL` carry it. Open `https://192.168.1.10/` (with the port if it is not 443). On Windows and macOS, allow Docker Desktop through the firewall for private networks. Do not forward these ports from the internet.

Caddy then issues the certificate from **its own certificate authority**, so every device warns until it trusts that authority. An administrator downloads its root certificate (the public part only) from the setup assistant: *Administration → Setup → Run the assistant again → Other devices* (`/welcome/devices`), which also carries the table below. PHP reads the file where Caddy wrote it (both run as `www-data`; checked in the image's process list on 2026-12-29, the download itself only against a stand-in file **(validate)** on a running installation). Or copy it out of the server:

```
docker compose -f compose.prod.yaml cp pms:/data/caddy/data/caddy/pki/authorities/local/root.crt pms-root-ca.crt
```

Send the file to each device by a way you trust (cable, USB stick, your own share) and install it:

| Device | Where |
|---|---|
| Windows | `certutil -addstore -user Root pms-root-ca.crt`, or open the file → *Install certificate* → *Trusted Root Certification Authorities* |
| macOS | Open it in Keychain Access, then set it to *Always Trust* |
| iPhone, iPad | Open the file, install the profile in *Settings*, then enable it under *General → About → Certificate Trust Settings* |
| Android phone | *Settings → Security → Encryption & credentials → Install a certificate → CA certificate* (names vary) |
| Firefox (any system) | Keeps its own list: *Settings → Privacy & Security → Certificates → Import* |
| Linux (Chrome) | *Settings → Privacy and security → Security → Manage certificates → Authorities → Import* |

The device steps are not tested here **(validate)**. Limits:

- Many TVs and set-top boxes (most smart TV browsers, and often Google TV / Android TV) offer no way to add a certificate authority, or their apps ignore added ones. They either let you accept the warning each time, or cannot connect at all **(validate)** per model.
- **Google Cast does not work** this way: a Cast device accepts only publicly trusted certificates. Use [HTTPS in the image](#https-in-the-image) with a real host name.
- Anyone who gets the authority's private key (in the `data` volume and in backups) could impersonate sites to the devices that trust it. Keep both as safe as the server, and remove the certificate from devices you give away.
- The authority is kept in `/data/caddy` and saved in backups, so devices keep trusting it after a restore. Deleting the volume without a backup means installing a new certificate everywhere.

### HTTPS in the image

Sign-in cookies are `Secure`, and Cast needs a publicly trusted certificate on a real host name, so a server other people or devices reach needs HTTPS. The image can do it itself with [Caddy](https://caddyserver.com/), which gets and renews a Let's Encrypt certificate:

1. Make a public DNS name (`pms.example.com`) resolve to the server and forward **ports 80 and 443** from the internet to it. Let's Encrypt proves you own the name by connecting to those ports; a server that is not reachable from the internet cannot get a certificate this way.
2. In `.env`: `PMS_TLS_DOMAIN=pms.example.com`, `PMS_BIND=0.0.0.0`, `PMS_HTTP_PORT=80`, `PMS_HTTPS_PORT=443` (or other host ports, with the router forwarding 80 and 443 to them). `PMS_TLS_EMAIL` is optional (expiry notices). `PMS_BASE_URL` defaults to `https://<domain>/`.
3. `docker compose -f compose.prod.yaml up -d --build`. The first request can take a few seconds while the certificate is issued; `docker compose logs pms` shows Caddy's progress.

What changes inside: Caddy listens on 80 and 443 (it may bind them without being root) and passes everything to Nginx, which then listens on the loopback only and trusts the client address Caddy reports. Plain HTTP stays available on the same host and every other address; Caddy only answers the certificate challenge there. HTTPS answers add `Strict-Transport-Security`. Certificates and the account key live in `/data/caddy` (inside the volume; Let's Encrypt ones are reissued if lost, so a backup does not need them).

**No internet-facing server (a LAN-only name with a DNS-01 certificate):** the stock Caddy cannot do DNS-01. Get the certificate elsewhere (acme.sh, certbot, your router or NAS), put the two files in the data volume, for example `/data/config/tls/fullchain.pem` and `privkey.pem`, and set `PMS_TLS_DOMAIN` with `PMS_TLS_CERT` and `PMS_TLS_KEY` to those paths. Caddy then serves them and does not contact Let's Encrypt; renewing and replacing the files is yours (restart the container to load new ones). Plain paths only: letters, digits, `.`, `_`, `-`, `/`.

The internal authority was verified with the image (2026-12-10, Docker Desktop on Windows): HTTPS by address verifies against the copied root certificate and the authority survives a restore. Not rehearsed against the real Let's Encrypt **(validate)**: the HTTPS path was tested with a self-signed certificate and `--resolve`; the ACME issuance is Caddy's own, standard configuration.

Processes and logs: `docker compose -f compose.prod.yaml logs -f pms` shows every process. Check the installation with `docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:doctor`. Docker keeps three log files of 10 MB per container; the application's own log files (`writable/logs`) are deleted after 30 days.

The container is *unhealthy* when it is not ready, when a process (web server, either job worker, stream supervisor, scheduler, Caddy) is not running, or when Nginx does not answer. Docker does not restart an unhealthy container by itself; processes that exit are restarted inside it.

**Backups.** The `data` volume is the whole state (database, secrets, uploads, subtitles, logs, cache). The container saves the database, the uploads, the downloaded subtitles, the encryption key and, with `PMS_TLS_INTERNAL`, the certificate authority once a day to `/backup`, in the format of [Backups](#backups), and keeps the newest 14 (`PMS_BACKUP_KEEP`). By default that is a second Docker volume on the same disk; set `PMS_BACKUP_PATH` to a folder on another disk. A backup holds the key and every account: keep it as safe as the server. The certificate authority files are read and written as the web account, so a link planted by it cannot reach other files.

```
docker compose -f compose.prod.yaml exec pms pms-backup                    # one now
docker compose -f compose.prod.yaml stop
docker compose -f compose.prod.yaml run --rm pms pms-backup restore pms-<time> --yes --replace
docker compose -f compose.prod.yaml up -d
```

`pms-backup restore` without a name lists what there is.

Update: `git pull`, then the install script again (or `docker compose -f compose.prod.yaml up -d --build`). The migrations run at every start. When an existing database has migrations waiting, a backup is made first (nothing is pruned at that moment); if it fails, the database is left unchanged and the container stays unhealthy. To roll back, check out the previous revision and restore that backup.

**Video conversion** is off until an administrator switches it on in *Settings* ([STREAMING §8](STREAMING.md#8-video-transcoding-opt-in)). It works in software without any change here, at a high CPU cost.

**Hardware acceleration** is optional and has not been tried on any graphics card **(validate)**. It needs a Linux host.

- Intel (Quick Sync) and AMD: set `PMS_VAAPI=true` in `.env` (adds the Mesa driver and, on x86-64, Intel's to the image), add `devices: ["/dev/dri:/dev/dri"]` to the service and rebuild. At start the container makes `www-data` a member of the group that owns `/dev/dri/renderD*`.
- NVIDIA: install the NVIDIA Container Toolkit, add the GPU reservation and `NVIDIA_DRIVER_CAPABILITIES=compute,video,utility` shown in the comment of `compose.prod.yaml`, and rebuild.

Then choose the encoder in *Settings* and run the health check: `h264_vaapi` or `h264_nvenc` must be OK. While it is not, video is converted in software. Settings in `.env`: `pms.videoAccelDevice` (default `/dev/dri/renderD128`), `pms.maxVideoTranscodes` (1), `pms.videoThreads` (0). The development stack (`compose.yaml`) would need the same device in `streamer` and `worker`.

Not tested yet: a real library, real playback and TMDB from inside this image **(validate)**; the check above ran on an empty media folder.

### Behind another reverse proxy (aaPanel, Nginx Proxy Manager, plain Nginx)

Point the proxy at `http://<server>:<PMS_HTTP_PORT>` (default 7890, plain HTTP; the HTTPS port is for clients, not for a proxy). With the default `PMS_BIND=127.0.0.1` only the same computer reaches the port: for a proxy on another machine set `PMS_BIND` to the LAN address or `0.0.0.0`.

**Do not let the proxy buffer or cache `/stream/`.** Nginx delivers the media itself (X-Accel-Redirect); a proxy in front that buffers the response, or caches it, delays the first byte and playback starts late even on a fast line. Measured on a live installation (2026-12-11): the time to first byte of `/stream/…/file` dropped after buffering was switched off for that path. Put this in the proxy's configuration, above the general `location /` (in aaPanel: *Website → Setting → Reverse proxy → Config file*, and check it survives later edits made in the panel):

```nginx
location ^~ /stream/ {
    proxy_pass http://192.168.1.5:7890;        # the same address as in location /
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header Range $http_range;
    proxy_set_header If-Range $http_if_range;

    proxy_buffering off;
    proxy_request_buffering off;
    proxy_cache off;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
}
```

To measure: `curl.exe -s -o NUL -r 0-1048575 -w "ttfb=%{time_starttransfer}s code=%{http_code}\n" <stream address>` once against the server directly and once through the proxy; the two should be close.

Other points:

- A proxy that sends plain HTTP to the HTTPS port (`connection reset by peer` in its log) or the old default port 8080 (`connection refused`) has the wrong upstream.
- Behind Cloudflare, free plans restrict video through the proxy; a stream that starts late or is cut (`upstream prematurely closed connection`) is a reason to try the host name with the proxy switched off (DNS only) **(validate)**. Certificate issuance by file challenge also fails when `/.well-known/acme-challenge/` is not served from the proxy's site root; use DNS validation instead.

Set `PMS_TRUSTED_PROXIES` (in `.env` or the shell) to the address or CIDR range the server sees the proxy as; with Docker this is usually the bridge gateway, not `127.0.0.1`. The proxy must send `X-Forwarded-For`. Without it every visitor shares the proxy's address, so one of them can use up the sign-in limits for all. Leave it empty when clients connect directly.

### More media folders

Set `PMS_MEDIA_PATH_2` (and `_3`, `_4`) in `.env` to further folders and run `docker compose -f compose.prod.yaml up -d`. Each is mounted read-only at `/media/media2` (and so on) and appears in the folder picker as the root `media2`. Removing the setting makes that root unavailable; nothing in the catalog is deleted for that. The unused slots are empty Docker volumes that the application does not see.

For more than four, add an untracked file such as `compose.media.yaml` that mounts them with `:ro` below `/media/`, set `pms_mediaRoots` in `.env` to **all** roots (it replaces the automatic list), for example `main:/media/main,disk5:/media/disk5`, and add `-f compose.media.yaml` to every `up` command (the install script does not). A root key has lower case letters, digits, `_` and `-`.

## Public demo

A second, separate installation of the published image in demo mode, such as `demo.personal-media.com`: visitors come straight in, with no sign-in form, see every page and change nothing ([SECURITY](SECURITY.md#public-demo)). Its Compose file, Nginx configuration, firewall script and the order of work are in [`deploy/demo/`](../deploy/demo/README.md).

| Setting | Meaning |
|---|---|
| `PMS_DEMO` | `1`, `true` or `yes` (lower case) switches demo mode on; anything else, and empty, leaves it off. Only from the environment, never from the web. |
| `PMS_DEMO_PASSWORD` | Password of the `demo` administrator. Visitors come in without it; only a browser that sends no cookies, or an address that opens too many sessions, gets the sign-in form, with this password filled in. It is public: use it nowhere else. |

To see that demo mode is on: `docker compose exec -T pms grep -x 'export pms_demo=true' /run/pms/env` prints the line. Never switch it on for an installation that holds real accounts or history.

## Docker Compose (development)

Setup:

1. Copy `.env.example` to `.env`.
2. Optionally set `PMS_HTTP_PORT` (default 7890) and `PMS_MEDIA_PATH`.
3. Run `docker compose up -d --build --wait`.
4. Run `docker compose exec -u www-data php php spark migrate --all`.
5. Create the first administrator: open the site (it sends you to `/setup`) and type the code that `docker compose exec -u www-data php php spark pms:setup:code` prints, or use the command line: `docker compose exec -u www-data php php spark pms:user:create <name> --admin` (add `--password-stdin` and `-T` to pipe the password; without `--admin` the account is a member). Reset a password with `spark shield:user password -n <name>`, which shows the typed text.
6. Open `http://localhost:7890` and sign in. Under the sign-in form, *Sign in as administrator* signs in as the first administrator and *Sign in as guest* as a member who sees everything shared (`guest@pms.test`, made on the first use). Both exist only in the development environment and on `localhost` ([Security](SECURITY.md)).

Check the stack with `docker compose exec -u www-data php php spark pms:doctor` ([Health check](#health-check)).

Run spark as `www-data` so that log files stay writable by PHP-FPM. The database is the file `writable/pms.db` in the shared `writable` volume (SQLite needs the containers to see one local file system, so keep it in the named volume, not in a folder mounted from Windows or a network share).

HLS trial: add `--mode remux` or `--mode audio` (and optionally `--audio <stream index>`) to `poc:grant`; `php spark poc:seek <id> [seconds]` shows the session state or restarts it elsewhere. After changing supervisor code run `docker compose restart streamer`.

The Compose project is named `pms`. A second checkout (for example a Git worktree) must set its own project name with `-p`, or its commands act on the containers of the first one.

Direct Play trial: `php spark poc:grant <path inside the media folder>` prints a playback URL, and `php spark poc:revoke <id>` withdraws it (any session, also those of accounts). Scanned files are played through `POST /api/v1/playback` ([API](API.md#playback)). Subtitles need a running worker, which reads the media and writes WebVTT into `pms.cachePath`; the `convert_subtitle` job can read a whole video file and take minutes.

| Service | Contents |
|---|---|
| `nginx` | Shared includes; bound to `127.0.0.1` until authentication and TLS exist |
| `php` | PHP 8.4 FPM (8.3 with `PMS_PHP_VERSION=8.3` in `.env`, then rebuild), Composer, FFmpeg, Python and GuessIt; runs `composer install` on start |
| `streamer` | Same image, runs `spark stream:supervise` as `www-data`; exactly one instance |
| `worker`, `worker-interactive` | Same image, run `spark jobs:work` as `www-data` for the queues `default,interactive` and `interactive` ([Background jobs](#background-jobs)) |
| `scheduler` | Same image, runs `spark jobs:schedule` at the start of every minute as `www-data`; replaces cron |

- Media is mounted `:ro`. Without `PMS_MEDIA_PATH` it is an empty named volume. Keep a real media folder **outside** the repository, which is mounted writable.
- Dependencies, `writable/` and the cache are named volumes. Logs: `docker compose exec php ls writable/logs`.
- Casting is off until an administrator enables it, and needs `app.baseURL` to be an HTTPS address a television can resolve and trust (the browser then loads Google's Cast script from `www.gstatic.com`). Casting cannot be tested against `localhost`; it needs a LAN hostname with a trusted certificate (see [STREAMING §9](STREAMING.md#9-google-cast)). On Windows, bind-mount speed and firewall rules differ from production; verify streaming and Cast on Linux.
- Do not publish the built images (FFmpeg licensing).

### Test database

Database tests run on SQLite (ADR-18) and wipe their file, `writable/pms-test.db`. To run parts of the suite at the same time, give each its own file with `-e database_tests_database=/var/www/pms/writable/pms-shard-1.db`: two runs on one file wipe each other's tables.

```
docker compose exec php vendor/bin/phpunit
```

`docker compose exec php composer check` runs the tests together with the other checks ([Contributing](../CONTRIBUTING.md#checks)).

### Background jobs

The `worker`, `worker-interactive` and `scheduler` services run the queue (in the production image: the processes of the same names). The image holds the tools jobs call (FFprobe, FFmpeg, Python with GuessIt), and media stays mounted read-only.

- Until `php spark migrate --all` has run, both log database errors: the worker exits and is restarted by Compose, and the scheduler tries again the next minute. After the first migration the worker can take up to a minute to come back; `docker compose restart worker worker-interactive` skips the wait.
- The worker loads code and configuration when it starts. After changing code or configuration that jobs use, run `docker compose restart worker worker-interactive`. The scheduler starts a new process each minute and needs no restart.
- Follow them with `docker compose logs -f worker scheduler`.
- Two workers run: one takes every job (`--queue default,interactive`), the other only the `interactive` queue, so that something a person is waiting for is not held up by a long scan or lookup. More are safe (`docker compose up -d --scale worker=2 --wait`). SQLite allows one writer at a time; a job must not keep a write transaction open for long.
- To serve another queue or drain it once, run a second worker by hand: `docker compose exec -u www-data php php spark jobs:work --queue <name> --stop-when-empty`.

How the commands behave in Docker:

- `jobs:work` serves the queue `default`; `--queue a,b` selects others. `--stop-when-empty`, `--max-jobs` and `--sleep` are optional.
- On SIGTERM, SIGINT, SIGQUIT or SIGHUP the worker finishes the current job, or takes it back to the queue if the handler supports that, and exits. Give it time before killing it (Compose allows 60 s); a killed job is recovered after 300 s.
- A worker exits with an error when the database goes away. The process manager must restart it.
- `jobs:schedule` runs once a minute. It also recovers stale jobs, prunes old ones and deletes application log files older than 30 days (`Jobs::$keepLogDays`).
- Both need the `pcntl` extension for clean shutdown (Linux).

### Libraries

Accounts manage their libraries in the browser (account menu → *Libraries*). Put your media folder in `PMS_MEDIA_PATH`; it appears in the folder picker as the root `main`. Administrators can use all of it and give other accounts parts of it under *Folder access*. After updating, run `php spark migrate --all`.

Libraries can also be managed with spark (as `www-data`). Those created this way belong to the server and only administrators see them:

```
php spark library:create "Movies" movies --every 360
php spark library:add-folder <library id> <root key> [path below the root]
php spark library:scan <library id> [--full] [--accept-empty [folder id,...]]
php spark library:list
php spark library:purge-missing <library id>
php spark library:remove-folder <folder id> [--delete-entries]
php spark library:delete <library id> [--delete-entries]
```

`library:scan` only queues: a `jobs:work` process runs it, and `jobs:schedule` queues the `--every` scans. A folder that is unavailable or suddenly empty changes nothing; use `--accept-empty` only after deliberately emptying it. These commands never change media files.

### Sonarr and Radarr

The server can scan as soon as Sonarr or Radarr has imported a file, instead of at the library's next scheduled scan ([API](API.md#scan-trigger)):

1. In the server: *Administration → Integrations → Make a key*. Copy the key; it is shown once.
2. In Sonarr or Radarr: *Settings → Connect → + → Webhook*.
   - Triggers: *On Import* (*On File Import*), *On Upgrade* and *On Rename*; others are not needed.
   - URL: `https://<your server>/api/v1/integrations/scan`, method `POST`.
   - Username: anything (for example `sonarr`); Password: the key.
3. *Test* should answer with success; it scans nothing.

The server maps the path Sonarr or Radarr sends to its libraries: when both containers mount the media at the same path, only the library holding the file is scanned; otherwise every enabled show library (Sonarr) or movie library (Radarr), mixed libraries included. A script can do the same: `curl -X POST -H "X-Api-Key: $KEY" -H "Content-Type: application/json" -d '{"path":"/media/tv/Show"}' https://<server>/api/v1/integrations/scan`. Never put the key in the address; such calls are refused.

### ntfy and webhooks

*Administration → Integrations → Add a target* sends news without anyone opening the site: an ntfy topic (the ntfy app on a phone; `https://ntfy.sh` or your own server) or a webhook address (Home Assistant, a script). Choose the news (new movies and episodes, title requests, a newer version) and use *Send a test*. The worker sends the messages, so it has to run, and the server needs to reach the address. A webhook secret makes each request carry `X-PMS-Signature` ([API](API.md#outgoing-notifications)).

### Moving from Plex, Jellyfin or Emby

Watched movies and episodes, and where each person stopped, can come along: *Administration → Import*.

1. Choose the server, type its address as this server reaches it (for example `http://192.168.1.10:8096`, Emby often `http://…:8096/emby`, Plex `http://…:32400`) and its key: Jellyfin and Emby *Dashboard → API keys*; Plex the `X-Plex-Token` of the account to import. Plex answers with the state of that one account: import the other people of a Plex Home each with their own token.
2. Map each user there to an account here, or skip them, and press *Preview*: it counts what would change and lists what was not found, without changing anything.
3. *Import*. Running it again changes nothing.

Titles are found by the TMDB, IMDb or TVDB numbers this server already knows (after its metadata lookup, or from NFO files), episodes by show, season and number; nothing is guessed by name. Only what the account may see is imported, a watched title is never made unwatched, and progress newer here wins. The worker does the reading, so it has to run, and the key is forgotten when the import ends or an hour after the last step. Field names follow the published APIs and were not tried against running servers **(validate)**.

### Metadata

With `pms.tmdbToken` set, a running worker looks up titles after each scan and downloads their artwork into `pms.cachePath/artwork`. Without it the catalog works as before.

```bash
php spark metadata:fetch [--retry]   # queue a lookup; --retry also repeats unmatched and failed titles
php spark metadata:review [--page N] # titles whose match waits for a decision
```

TMDB allows keeping its data for six months at most. The scheduled job refreshes it after `metadata.refreshAfterDays` (150) and deletes what it could not refresh after `metadata.expireAfterDays` (175, capped at 180); both need the worker and cron to run. Database backups contain TMDB data too: do not keep them, or restore them without starting the worker, longer than that **(validate)**.

The cache can be emptied: missing pictures are downloaded again within 15 minutes. The web server user needs read access to the files the worker writes there.

## Health check

`php spark pms:doctor` verifies PHP version and extensions, database and extensions, binaries and versions, GuessIt import, writable directories, media roots readable and not writable, free disk space, TMDB reachability, and running workers. The admin Health page shows the same results as last recorded by the job worker, which runs the check every hour and when an administrator asks (job `health_check`); PHP-FPM runs no program for it. Recorded results describe the worker's account and environment.

Each line is `OK`, `WARN`, `FAIL` or `SKIP`. The command exits non-zero if anything failed; warnings do not change the exit code. It changes nothing by default: permissions are asked, never tried, external programs run without a shell, and no token, password or key is printed. `php spark pms:doctor --fix` first creates the writable subdirectories and the cache directory when they are missing, as the account that runs it, and then checks; it never creates anything inside a media root, never changes permissions or ownership, never touches a file, and does not migrate the database or start processes (those lines in the results say what to run). Run it as the web or worker account, so that the new directories belong to it.

**Daily backup.** In the Docker installation the health check also reads a small file left by the backup loop (`/data/status/backup`: when the newest complete backup was made, when it was last tried, how it went). A backup older than 36 hours is `FAIL`, and the administrators are emailed if alerts and mail are set up (Administration > Server); a failed last try after a recent backup is `WARN`. Once a week the newest backup is also restored into a scratch folder and opened (`pms-backup trial <name>` does the same by hand); nothing live is touched. A failed test restore is `FAIL`, and none for ten days is `WARN`. A server that is down cannot send mail, so also watch the public address from outside, for example with an uptime monitor.

**One file that will not stream.** Administrators find *Why not?* beside every file of a library: the page shows the file's streams, what the server would do for the Cast reference devices and why, and runs the trial below in the worker. On the command line, `pms:playback:probe <absolute path of the file>` (in Docker: `docker compose -f compose.prod.yaml exec -u www-data pms pms-spark pms:playback:probe /media/main/Shows/<file>`) prepares the first seconds of the file the way a stream does and reports `OK` or the reason, with FFmpeg's message and command line. `--mode audio_transcode` tries the sound converted to AAC; `--seconds` is how long to wait for the first segment. It reads the file and writes only below `<cache>/probe`, never into a media root. It tells whether the server can prepare the file, not whether a television accepts it: a Cast receiver can still refuse a stream that FFmpeg prepared **(validate on the device)**.

```
docker compose exec -u www-data php php spark pms:doctor
```

**Run it as the account of PHP-FPM and the workers** (`www-data`): permissions are reported for the account that runs it, and as root they mean little. It sees the command line PHP and the site's `.user.ini` files, not the PHP-FPM or Nginx configuration, and runs with the environment of that shell, which can differ from the environment of the workers (`PATH` for example).

| Area | Fails | Warns |
|---|---|---|
| PHP | older than 8.3; a missing extension; `proc_open`, pcntl or `posix_kill` unavailable; no Argon2id | `zend.exception_ignore_args` off (as in the development image) |
| Database | no connection; tables missing; on PostgreSQL `pg_trgm` or `unaccent` not offered by the server | SQLite: journal mode other than WAL, less than 1 GiB (or less than twice the file) free next to the file; PostgreSQL: older than 18, an extension not created yet |
| Binaries | FFmpeg, FFprobe or Python cannot run; Python older than 3.10 | FFmpeg or FFprobe older than 6.1 or of unknown version; `setpriv` unusable or switched off |
| GuessIt | cannot be imported by `pms.pythonPath`; batch script missing | |
| Directories | `writable/{cache,logs,session,uploads}` or `pms.cachePath` missing, not writable or inside a media root | run as root |
| `open_basedir` | the command line PHP or `public/.user.ini` does not allow the application, cache or a media root | a `.user.ini` in the application directory does not ([`open_basedir`](#open_basedir)) |
| Media roots | none or an invalid entry; a root missing or unreadable; the root or one of its first 200 entries writable (deeper levels are not inspected) | |
| Disk space (`writable/` and `pms.cachePath`) | less than 1 GiB free | less than 5 GiB free, or the free space cannot be told |
| TMDB (only with `pms.tmdbToken`) | token rejected | no usable answer |
| Processes | no job worker alive (a worker of the `default` queue touches `writable/worker.alive`, and a running job's heartbeat counts too); stream supervisor lock free; no scheduled job for longer than its interval plus 3 minutes | the last scheduled job is still waiting or running, so the scheduler cannot be judged |

Right after the first start, give the worker and scheduler about a minute. A worker is recognized by a file it touches every few seconds, so `writable/` has to be shared by every container or account that runs a worker and the web interface. The scheduler is recognized by the jobs it queued, so one that stopped moments ago still passes.

## Updates

`git pull`, then `./install.sh` or `install.ps1`: the image is rebuilt and the migrations run at start. `install.sh` first asks GitHub whether the checks of this revision failed and stops if they did (no answer never stops it; `PMS_SKIP_CI_CHECK=true` skips the question). If the new version does not start because its backup failed, the database is untouched and `install.sh` starts the previous image again; if it failed later, nothing is replaced and the script says how to go back. Roll back by checking out the previous revision and restoring the backup made before the upgrade (the image makes one before it runs new migrations).

**Notice of a new version.** Once a day the server asks `api.github.com` for the latest commit on `main` of this repository (a public address, no account data sent; set `PMS_UPDATE_REPO=owner/name` for a fork) and compares it with the revision it was built from (`install.sh` passes it as `PMS_COMMIT`). A published image (`compose.image.yaml`) knows its release instead (`PMS_RELEASE`, set when the image is built for a tag) and is compared with the newest release, so it is not told about changes on `main` that no image has yet. Administrators see a notice on every administration page, and *Administration > Updates* and *About* have *Check for updates*. Both pages ask GitHub as soon as they open, unless the checks are switched off, and show that they are asking; the button checks without leaving the page. The address carries a parameter GitHub has not seen yet, because GitHub's answer may otherwise be a minute old and miss a push made just before (validate). While an update runs, the page shows whether it waits for the host's script or runs, with the script's last line, asks the server every five seconds, says when the server restarts, and shows the result when it is over (`GET /admin/update/panel`). The daily check can be switched off on the Updates page. A build that does not know its revision (for example one made without `install.sh`) can show the latest version but cannot compare.

**The Update now button.** The container gives `./update/` to group 33 (its web account), mode 1770; the user that runs the cron line must own the folder (`sudo chown <user> update` if it does not). The container never controls Docker. The button writes a request into `./update/` (mounted at `/update`), and a small script on the host answers it: `deploy/update/pms-update.sh` runs `git pull --ff-only` and `docker compose -f compose.prod.yaml up -d --build --wait` with the new revision, and writes its result to `update/status.json` (details in `update/last.log`). It never resets, cleans or deletes: with local changes to tracked files or a branch that cannot fast-forward it stops and says so. `install.sh` sets it up: it asks once whether administrators may update with one button and, on yes, adds one cron line, every minute, to the crontab of the user who ran it (with `sudo`, of the user behind `sudo`), provided that user may use Docker. The answer is kept in `.env` as `PMS_UPDATER` (`on` or `off`; set `on` there to set it up without the question, for example when the script runs without a terminal), and the summary at the end says whether the button is on. By hand the line is (the script touches `update/alive`, which is how the interface knows it is there):

```
* * * * * /path/to/Personal-Media-Server/deploy/update/pms-update.sh
```

Without it the button is not offered and the update stays manual. The image makes a database backup before new migrations run; if the new version does not start, the status says so and how to go back (`git checkout <old revision>`, then `./install.sh`). Windows (`install.ps1`) has no updater script: the notice works, the update is manual.

## Backups

`deploy/backup/pms-backup.sh` does backup, verification and restore (the Docker services below run it). PMS never backs up or touches media.

| Saved | Contents |
|---|---|
| `database.sqlite` | A consistent copy of the SQLite file made with `VACUUM INTO` while the application runs (it reads one snapshot of the write-ahead log): accounts, profiles, PIN hashes, settings, jobs, audit events and every later table. One self-contained file, checked with `PRAGMA integrity_check` and `foreign_key_check` |
| `uploads.tar.gz` | `writable/uploads` (uploaded avatars and other files that cannot be rebuilt; anything new of that kind belongs there) |
| `subtitles.tar.gz` | The downloaded subtitles (`pms.subtitlesPath`, default `writable/subtitles`); absent when that folder does not exist, and in backups made before it was saved (a restore of those leaves the current subtitles) |
| `config.tar.gz` | `.env` (including `encryption.key`), `compose.override.yaml` if present, and the files in `PMS_BACKUP_EXTRA_FILES` |
| `manifest.txt`, `SHA256SUMS` | Format, time, database engine and version, applied migrations, checksums |

Not saved: media, the HLS and subtitle cache, logs, downloaded artwork, application code (it comes from the release), the rows of `ci_sessions`, `playback_sessions`, `devices` and `device_pairings`, and the access tokens in `auth_identities`, so a restore cannot revive a sign-in, playback grant or removed device that ended after the backup. Everyone signs in again, in the browser and on apps and televisions. Other changes made after the backup are lost too, including password and PIN changes: the old ones apply again.

- Each backup is a directory `pms-<UTC time>` inside `PMS_BACKUP_PATH`. It appears under that name only when complete and checked. The newest 14 are kept (`PMS_BACKUP_KEEP`; 0 keeps all).
- The folder must exist. The script refuses one inside a media root (`pms.mediaRoots`, also through symlinks or another mount) or inside the application directory.
- **A backup is as secret as the server.** It is not encrypted. Directories and files are created for their owner only; keep the folder away from web roots, shares and repositories, and encrypt copies that leave the machine. Without `.env` a restored installation cannot decrypt values encrypted with the old `encryption.key`.
- Copy backups to another disk or machine; PMS does not do that.

The script needs only `sh`, GNU tools and the PHP of the application (`PMS_PHP_BIN`, default `php`), and finds the file in `database.default.database` (a bare name lives in `writable/`; `PMS_SQLITE_PATH` overrides). A restore replaces the file with one rename: the old file and its `-wal`/`-shm` stay beside it as `<file>.before-restore-<time>`, so that the old log never meets the new file. It refuses a `.env` that still names another database driver, and refuses while another process is writing and without `--replace` when the file has content. Stop PHP-FPM, the worker, the scheduler and the streamer first, then check that the web and worker account can write the restored file and its folder. The session, playback and device rows and tokens named above are deleted from the copy.

### Docker

Set `PMS_BACKUP_PATH` (in `.env` or the shell) to an existing folder outside the repository and the media folder. The extra Compose file adds one-off `backup` and `restore` services based on the application image. Use the same `-p` project name as for the stack, if any.

```
docker compose -f compose.yaml -f deploy/backup/compose.backup.yaml run --rm backup
docker compose -f compose.yaml -f deploy/backup/compose.backup.yaml run --rm backup verify /backup/pms-<time>
```

Restore (first stop everything that uses the database):

```
docker compose stop nginx php streamer worker scheduler
docker compose -f compose.yaml -f deploy/backup/compose.backup.yaml run --rm restore /backup/pms-<time> --yes --replace
docker compose up -d --wait
docker compose exec -u www-data php php spark migrate --all
```

- On a new machine, first take `.env` out of `config.tar.gz` (`tar -xzf config.tar.gz` in a private folder), place it in the repository root, then `docker compose up -d --wait php` to create the volumes. `--replace` is not needed for a missing or empty database file.
- Docker Desktop **creates** a missing `PMS_BACKUP_PATH` folder instead of failing, so check the spelling: a new path under the media folder would leave an empty directory there (the script still writes nothing into it). Linux Docker Engine should refuse a missing folder **(validate)**.
- On Windows the owner-only file modes do not restrict other Windows users; restrict the folder itself.
- The services protect the media root `main`. A media root added only in `compose.override.yaml` must also be added to `pms_mediaRoots` and mounted in `compose.backup.yaml`.

### What restore does

1. Checks the files and checksums. Checksums detect damage, not deliberate changes: restore only backups you trust.
2. Refuses without `--yes`, while another process is writing to the database, or on a database file with content without `--replace`.
3. Copies the saved file next to the database, checks it, then replaces the database with one rename; the old file and its log stay as `<file>.before-restore-<time>`. On any error nothing changes.
4. Puts the saved uploads in place and keeps the former ones as `writable/uploads.before-restore-<time>`; the subtitles the same way (`subtitles.before-restore-<time>`). Delete those directories after checking.

To roll back a failed update, check out the code the backup was made with (see the migrations in `manifest.txt`), then restore with `--replace`.

### Rehearsals

| Date | Environment | Result |
|---|---|---|
| 2026-12-05 | Docker Desktop 29.10.1 on Windows, PostgreSQL 18.7 (before T10.9) | Backup, `down -v`, restore into new volumes: all table contents equal except the omitted sessions; uploaded test file identical and writable by the web user; sign-in and PIN profile selection work. `--replace` over changed data: equal again. Unprivileged database owner: backup and restore work. Forced error after the drops: rolled back, data and uploads unchanged. Refused: running stack, missing `--replace` or `--yes`, damaged copy, folder under the media or repository folder (also with different letter case). Native-style run reading a quoted `.env`: backup works |
| 2026-12-06 | Docker Desktop on Windows, PostgreSQL 18 (before T10.9; the script no longer handles PostgreSQL) | With the search extensions, `public.pms_fold` and its indexes, on the 20,000-file benchmark data: restore with `--replace`, into an empty database, and into an empty database of an unprivileged owner; search works afterwards |

The uploaded file was placed by hand: avatar upload does not exist yet. The data set was tiny, so timing says nothing about a real library.

## Capacity notes

16 GB is ample for PMS; the limits are CPU and disk. Starting points (tune after the proof of concept): PHP-FPM `max_children` 20, two job workers (one for interactive jobs only), stream limits from [STREAMING §5](STREAMING.md#5-hls-pipeline-remux-and-transcode). Place the cache on a disk with enough free space for the configured cap.

### Browsing speed (NFR-04)

**Measured on PostgreSQL, before ADR-18; repeat on SQLite (T10.9 did not) (validate).** Measured 2026-12-06 with a PostgreSQL seed script (removed with PostgreSQL): 20,000 files (8,000 movies, 400 shows with 12,000 episodes), genres, 75,600 credits, and one profile with progress on 5,000 titles, 20,000 history rows and 840 favorites and watchlist entries. Docker Desktop on a Windows development PC, PostgreSQL 18, `CI_ENVIRONMENT=production`, signed-in requests through Nginx on the same machine, median of 15:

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

## Checks

GitHub runs no tests, neither on a push nor for a release. Run `composer check` and the player scripts before publishing ([Contributing](../CONTRIBUTING.md#checks)).
