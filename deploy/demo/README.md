# Public demo: installation

The demo at `demo.personal-media.com` is a second installation of the published image in demo mode: visitors come straight in, with no sign-in form, see everything and change nothing. Design: [public demo](../../docs/superpowers/specs/2026-12-23-public-demo-design.md). It shares nothing with a real installation on the same server: own Compose project, volumes, network and port (`127.0.0.1:7895`).

Needs a Linux server with Docker and Docker Compose, Nginx on the host with a certificate for the name, and root.

Remaining risk: a flaw that escapes the container, or heavy traffic, affects the server and its connection.

## The order matters

The library is filled with demo mode **off**, so during that time the site is open to **your address only**. The demo password is published: never leave the site open to everyone with demo mode off.

### 1. DNS and files

Create an `A` record (and `AAAA`, if the server has IPv6) for `demo.personal-media.com` pointing at the server. `nginx.conf` works with both settings of the record in Cloudflare, unchanged:

- **Proxied** (orange cloud): the server's address stays hidden. Serving video through the proxy is restricted outside Cloudflare's paid services, and Cloudflare may limit it ([terms](https://www.cloudflare.com/service-specific-terms-application-services/), *Content Delivery Network*). Set *SSL/TLS* to **Full (strict)**, which needs a valid certificate on the server, and leave *Rocket Loader* and *Email Address Obfuscation* off for this name: they add scripts of their own, which the application's content security policy blocks.
- **DNS only** (grey cloud): avoids that restriction, but shows the server's address.

Get the files of the release you are going to run, and make the media folder. Open a root shell first (`sudo -i`): the source folder must belong to root, because `update.sh` later runs as root what is in it, and whoever could write there would be root. The media folder belongs to `nobody`, the account that converts the films.

```bash
git clone --branch vX.Y.Z --depth 1 https://github.com/LogicFramework/Personal-Media-Server.git /opt/pms-demo-source
install -d -o nobody /srv/pms-demo/media
cd /opt/pms-demo-source/deploy/demo
```

All commands below run in this folder, in that root shell. The demo network uses `172.31.240.0/24`; if `docker compose up` answers `Pool overlaps`, another network has it: change the subnet and gateway in `compose.yaml`, the subnet in `firewall.sh` and the addresses in step 7.

### 2. `.env`

Create `.env` next to `compose.yaml` and `chmod 600 .env`:

```ini
# The first release that has demo mode, or a later one.
PMS_VERSION=X.Y.Z
DEMO_MEDIA=/srv/pms-demo/media
# Visitors come in without it. It is public all the same: a browser that sends no cookies gets the
# sign-in form with it filled in, so choose one used nowhere else. At least 10 characters, without
# the word "demo" (the account refuses it), no quotes, spaces or $.
PMS_DEMO_PASSWORD=
# Empty while seeding; 1 later. Nothing else on the line.
PMS_DEMO=
# Seeding only: your TMDB "API Read Access Token" and a public DNS resolver.
PMS_TMDB_TOKEN=
DEMO_DNS=1.1.1.1
```

Do not type the token into *Admin → Setup*: that stores it in the database, and it would stay in the demo.

### 3. Films

The script reads `films.json`, downloads and converts the films into the media folder. It runs inside the image (which has Python and FFmpeg), on one core, at low priority:

```bash
docker run --rm --cpus 1 --user "$(id -u nobody):$(id -g nobody)" \
  --cap-drop ALL --security-opt no-new-privileges --entrypoint nice \
  -v "$PWD/fetch_films.py:/demo/fetch_films.py:ro" -v "$PWD/films.json:/demo/films.json:ro" \
  -v /srv/pms-demo/media:/out \
  ghcr.io/logicframework/personal-media-server:X.Y.Z \
  -n 19 python3 /demo/fetch_films.py /demo/films.json /out
```

It handles files from the internet, so it sees only the script, the list and the media folder, never `.env`: keep it that way. Exit code `1` means some films failed (usually because Wikimedia limits how fast one address may take files): run the same command again, what is already there is skipped.

The demo container reads the files as `www-data`: `chmod -R a+rX /srv/pms-demo/media`.

### 4. Start, and the site for you alone

```bash
docker compose up -d --wait
```

Until step 7 nothing starts the container after a reboot: run that command again.

Nginx must be able to read the visitor's address from Cloudflare's header. This must print `http_realip_module` (without it, use the *DNS only* record and delete the `set_real_ip_from` and `real_ip_header` lines):

```bash
nginx -V 2>&1 | grep -o http_realip_module
```

Install both files where the `http {}` block of Nginx includes them, for example in `/etc/nginx/conf.d/`:

- `nginx-http.conf`, as `pms-demo-http.conf`: the limits. The site does not load without it.
- `nginx.conf`, as `demo.personal-media.com.conf`: the site. Put **your own address** in its `SEEDING ONLY` block and set two things in it: the certificate paths, and `limit_conn pms_demo_all`, the number of videos sent at once. Measure the server's **upload** speed; the number is half of it in Mbit/s, divided by 4 (100 Mbit/s: 12; 20 Mbit/s: 2). Each video gets about 3 Mbit/s (`limit_rate 384k`), so the demo leaves about half of the connection to everything else.

Then `nginx -t`, and reload Nginx. From another connection (a phone off Wi-Fi) the site must answer `403`. Do this before creating the account.

If the site refuses **you** as well, Nginx sees another address than the one you wrote: the access log says which. Never allow Cloudflare's addresses there; that lets everyone in.

#### With a panel

In a panel such as aaPanel the site's file holds only a `server {}` block, which the panel wrote:

- Put `nginx-http.conf` in a folder that the panel's main `nginx.conf` includes inside `http {}` (look for its `include` lines; in aaPanel `/www/server/panel/vhost/nginx/`), not in the site's own file.
- Into the site's `server {}` block copy what is between the two `SITE` lines of `nginx.conf`. Keep the panel's `listen`, `server_name`, certificate and certificate-renewal lines.
- Do **not** also use the panel's own *reverse proxy* function for this site: its location would compete with these, without their limits, and would pass on an address the visitor made up.
- Remove the panel's locations for static files, such as `location ~ .*\.(gif|jpg|png)$` and `location ~ .*\.(js|css)?$`: they win over `location /` and look for the application's files in the panel's own folder.
- The panel may put its lines back when you change the site there: look at the file again afterwards.

### 5. Account and library

```bash
pms() { docker compose exec -T -u www-data pms pms-spark "$@"; }

sed -n 's/^PMS_DEMO_PASSWORD=//p' .env | pms pms:user:create demo --admin --password-stdin
pms library:create Films movies         # prints the library's number; 1 on a new installation
pms library:add-folder 1 main
pms library:scan 1
pms library:list
```

The scan runs in the background (`docker compose logs -f pms`). When it has finished:

```bash
pms metadata:fetch
pms metadata:review                     # titles whose TMDB match waits for a decision
```

Sign in at <https://demo.personal-media.com/login/password> as `demo` (with demo mode off the front page asks for an email address, which this account does not have) and:

- decide the matches `metadata:review` listed and correct wrong ones;
- open the home page, every title and the people pages, and wait until posters and pictures are there: in demo mode nothing is fetched any more;
- mark some titles watched and leave several half-watched, so that the home page has something to continue (demo mode saves no progress);
- look through all the pictures (posters, backdrops, people): everyone will see them once the site is open;
- play a few films, and **every subtitle once**, until its text shows: it is converted at the first use, and then kept;
- open *Discover* and wait until the suggestions and all their covers are there: demo mode shows only what is stored;
- leave no import of a watch history open (*Admin → Import*): finish or cancel it;
- wait until *Admin → Jobs* shows nothing waiting or running, then sign out.

### 6. Turn demo mode on

In `.env`: empty `PMS_TMDB_TOKEN=`, delete the `DEMO_DNS` line, set `PMS_DEMO=1`. Then:

```bash
docker compose up -d --wait
```

**Check that demo mode is really on.** Only `1`, `true` or `yes`, in lower case, switch it on; `TRUE` or `on` are silently ignored, and so is the variable by a release that has no demo mode. This must print `export pms_demo=true`; if it prints nothing, stop here:

```bash
docker compose exec -T pms grep -x 'export pms_demo=true' /run/pms/env
```

`update.sh` refuses to run with any other value in `PMS_DEMO`.

### 7. Firewall

Read `firewall.sh`, then:

```bash
install -m 755 firewall.sh /usr/local/sbin/pms-demo-firewall
/usr/local/sbin/pms-demo-firewall unit > /etc/systemd/system/pms-demo-firewall.service
systemctl daemon-reload
systemctl enable --now pms-demo-firewall
```

The container may now answer requests and open nothing; connections it had opened before die with the rules. The unit also starts the container: Docker never starts it by itself (`restart: "no"`), so after a reboot, a crash or a power cut it comes up only once the rules are in place. A container that exits as a whole stays down until `systemctl restart pms-demo-firewall`. **Check from inside it**, replacing `192.168.1.1` with an address of your local network and `203.0.113.20` with the server's public address:

```bash
docker compose exec -T pms getent hosts example.com || echo "no name lookup: good"
for target in 172.31.240.1:22 192.168.1.1:80 203.0.113.20:443 1.1.1.1:443; do
  docker compose exec -T pms timeout 5 bash -c "</dev/tcp/${target%:*}/${target#*:}" 2> /dev/null
  echo "$target -> $?"
done
docker compose exec -T pms cat /proc/net/if_inet6
```

`getent` must print no address. Every target must end with `124` (no answer within 5 seconds) or `1` with `Network is unreachable`. `0` means it connected. A quick `1` usually means "refused": the packet arrived, so the rules do not hold (run the `bash -c` line without `2> /dev/null` to see which). The last command prints nothing.

Reboot the server. This must print `active`; if it does not, the demo stays down, and `journalctl -u pms-demo-firewall` says why:

```bash
systemctl is-active pms-demo-firewall
```

Then run the step 6 check and these again. A panel or another tool that rewrites the firewall can remove the rules while the container keeps running: after such a change, `systemctl restart pms-demo-firewall` and check again.

### 8. Open it to everyone

**First check that Nginx sees the visitors' real addresses.** Open the site from your computer and from a phone off Wi-Fi (which still gets `403`), then look at the first column of the access log (a panel keeps its own, in aaPanel under `/www/wwwlogs/`):

```bash
tail -n 20 /var/log/nginx/access.log
```

It must show your two public addresses. If it shows addresses of Cloudflare (`104.16.…`, `162.158.…`, `172.64.…`, `2a06:98c0:…`), stop: every visitor would count as the same few, and the limits would refuse them all. The `set_real_ip_from` and `real_ip_header` lines are then missing from the `server {}` block, or Cloudflare has new [address ranges](https://www.cloudflare.com/ips/).

Then delete the `SEEDING ONLY` lines from the Nginx configuration, `nginx -t`, reload.

From outside: opening the site lands in the app with no sign-in form; a banner says it is a demo; several films play and seek; a change (mark watched, edit a title, create an invitation) answers that changes are turned off. While a few players run, watch `docker stats` and the server's other services.

Then with a cold cache (a private window, or developer tools with *Disable cache*) open the home page, the film list and several titles, with the developer tools' *Network* panel open: no request may answer `429`. A `429` there means the limits in `nginx.conf` are too tight for one visitor; this prints the refusals Nginx logged for pages. Refusals under `/stream/` and `/artwork/` are not logged (their error log is off), so for videos and signed pictures the browser's *Network* panel is the only check:

```bash
grep -E "limiting (requests|connections)" /var/log/nginx/error.log | tail
```

## Later

- **Update:** `sudo /opt/pms-demo-source/deploy/demo/update.sh` moves to the newest release, pulls its image, puts its firewall in place and restarts; `--restart` only restarts. It stops the demo if demo mode was on and the new version does not have it. It runs what the source folder holds as root, so that folder must stay root's (step 1). If you cloned it as another user, run `sudo chown -R root:root` on it first. If it says that the Nginx files changed, bring the changes over by hand.
- **Change the library:** close the site again (the `SEEDING ONLY` block first), `systemctl disable --now pms-demo-firewall && /usr/local/sbin/pms-demo-firewall remove`, set `PMS_DEMO=`, the token and `DEMO_DNS`, and go on from step 3, without creating the account and the library again.
- **Remove:** remove the Nginx configuration, `docker compose down -v`, `systemctl disable pms-demo-firewall`, `/usr/local/sbin/pms-demo-firewall remove`, delete the unit, the installed script, the source folder and the media folder.
