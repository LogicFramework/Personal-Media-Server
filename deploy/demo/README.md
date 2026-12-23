# Public demo: installation

The demo at `demo.personal-media.com` is a second installation of the published image in demo mode: visitors come straight in, with no sign-in form, see everything and change nothing. Design: [public demo](../../docs/superpowers/specs/2026-12-23-public-demo-design.md). It shares nothing with a real installation on the same server: own Compose project, volumes, network and port (`127.0.0.1:7895`).

Needs a Linux server with Docker and Docker Compose, Nginx on the host with a certificate for the name, and root for the firewall.

Remaining risk: a flaw that escapes the container, or heavy traffic, affects the server and its connection.

## The order matters

The library is filled with demo mode **off**, so during that time the site is open to **your address only**. The demo password is published: never leave the site open to everyone with demo mode off.

### 1. DNS and files

Create an `A` record (and `AAAA`, if the server has IPv6) for `demo.personal-media.com` pointing at the server, **DNS only**: not proxied by Cloudflare, whose terms restrict serving video from your own server through its proxy **(validate against the current terms)**. The server's address is then visible.

Get the files of the release you are going to run, and make the media folder:

```bash
git clone --branch vX.Y.Z --depth 1 https://github.com/LogicFramework/Personal-Media-Server.git pms-demo-source
sudo install -d -o "$USER" /srv/pms-demo/media
cd pms-demo-source/deploy/demo
```

All commands below run in this folder. The demo network uses `172.31.240.0/24`; if `docker compose up` answers `Pool overlaps`, another network has it: change the subnet and gateway in `compose.yaml`, the subnet in `firewall.sh` and the addresses in step 7.

### 2. `.env`

Create `.env` next to `compose.yaml` and `chmod 600 .env`:

```ini
# The first release that has demo mode, or a later one.
PMS_VERSION=X.Y.Z
DEMO_MEDIA=/srv/pms-demo/media
# Shown on the sign-in page, so choose one used nowhere else. At least 10 characters, without the word "demo" (the account refuses it), no quotes, spaces or $.
PMS_DEMO_PASSWORD=
# Empty while seeding; 1 later.
PMS_DEMO=
# Seeding only: your TMDB "API Read Access Token" and a public DNS resolver.
PMS_TMDB_TOKEN=
DEMO_DNS=1.1.1.1
```

Do not type the token into *Admin → Setup*: that stores it in the database, and it would stay in the demo.

### 3. Films

The script reads `films.json`, downloads and converts the films into the media folder. It runs inside the image (which has Python and FFmpeg), on one core, at low priority:

```bash
docker run --rm --cpus 1 --user "$(id -u):$(id -g)" \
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

Install `nginx.conf` with **your own address** in the `SEEDING ONLY` block, then `sudo nginx -t` and reload Nginx. From another connection (a phone off Wi-Fi) the site must answer `403`. Do this before creating the account.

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

Sign in at <https://demo.personal-media.com/> as `demo` and:

- decide the matches `metadata:review` listed and correct wrong ones;
- open the home page, every title and the people pages, and wait until posters and pictures are there: in demo mode nothing is fetched any more;
- mark some titles watched and leave several half-watched, so that the home page has something to continue (demo mode saves no progress);
- look through all the pictures (posters, backdrops, people): everyone will see them once the site is open;
- play a few films, then sign out.

### 6. Turn demo mode on

In `.env`: empty `PMS_TMDB_TOKEN=`, delete the `DEMO_DNS` line, set `PMS_DEMO=1`. Then:

```bash
docker compose up -d --wait
```

**Check that demo mode is really on.** Only `1`, `true` or `yes`, in lower case, switch it on; `TRUE` or `on` are silently ignored, and so is the variable by a release that has no demo mode. This must print `export pms_demo=true`; if it prints nothing, stop here:

```bash
docker compose exec -T pms grep -x 'export pms_demo=true' /run/pms/env
```

### 7. Firewall

Read `firewall.sh`, then:

```bash
sudo install -m 755 firewall.sh /usr/local/sbin/pms-demo-firewall
/usr/local/sbin/pms-demo-firewall unit | sudo tee /etc/systemd/system/pms-demo-firewall.service
sudo systemctl daemon-reload
sudo systemctl enable --now pms-demo-firewall
```

The container may now answer requests and open nothing; connections it had opened before die with the rules. The unit also starts the container: Docker never starts it by itself (`restart: "no"`), so after a reboot, a crash or a power cut it comes up only once the rules are in place. A container that exits as a whole stays down until `sudo systemctl restart pms-demo-firewall`. **Check from inside it**, replacing `192.168.1.1` with an address of your local network and `203.0.113.20` with the server's public address:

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

Then run the step 6 check and these again. A panel or another tool that rewrites the firewall can remove the rules while the container keeps running: after such a change, `sudo systemctl restart pms-demo-firewall` and check again.

### 8. Open it to everyone

Delete the `SEEDING ONLY` lines from the Nginx configuration, `sudo nginx -t`, reload.

From outside: opening the site lands in the app with no sign-in form; a banner says it is a demo; several films play and seek; a change (mark watched, edit a title, create an invitation) answers that changes are turned off. While a few players run, watch `docker stats` and the server's other services.

Then with a cold cache (a private window, or developer tools with *Disable cache*) open the home page, the film list and several titles, with the developer tools' *Network* panel open: no request may answer `429`. A `429` there means the limits in `nginx.conf` are too tight for one visitor; this prints the refusals Nginx logged for pages. Refusals under `/stream/` and `/artwork/` are not logged (their error log is off), so for videos and signed pictures the browser's *Network* panel is the only check:

```bash
sudo grep -E "limiting (requests|connections)" /var/log/nginx/error.log | tail
```

## Later

- **Update:** `sudo ./update.sh` moves to the newest release, pulls its image, puts its firewall in place and restarts; `--restart` only restarts. It stops the demo if demo mode was on and the new version does not have it. It runs what the release holds as root.
- **Change the library:** close the site again (the `SEEDING ONLY` block first), `sudo systemctl disable --now pms-demo-firewall && sudo /usr/local/sbin/pms-demo-firewall remove`, set `PMS_DEMO=`, the token and `DEMO_DNS`, and go on from step 3, without creating the account and the library again.
- **Remove:** remove the Nginx configuration, `docker compose down -v`, `sudo systemctl disable pms-demo-firewall`, `sudo /usr/local/sbin/pms-demo-firewall remove`, delete the unit, the installed script and the media folder.
