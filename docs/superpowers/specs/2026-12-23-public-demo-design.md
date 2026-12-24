# Public demo — design

Status: draft, awaiting owner approval.

## Intent

A public installation at `demo.personal-media.com` where anyone signs in with one click, looks around and plays videos, without creating an account or installing anything. It persuades visitors and satisfies platforms that ask for a live demo. Nobody may change it, and it must not be a way into the server or the home network. The promotion posts wait until it is ready.

## Goals

- Visitors come straight in, with no form.
- Every page visible, including administration, read only.
- A refused action says it is off because this is a demo, and that it works after installing.
- About 50 short videos with posters and information from TMDB, so it looks like a real library.
- Small disk, CPU and memory footprint.

## Non-goals and anti-goals

- A phone app signs in with the demo's password (added 2026-12-24 at the owner's request, for the store reviewer of the Android app; the first design had no mobile sign-in). Televisions connect by pairing code (added 2026-12-23 at the owner's request, for store testers). No registration, no per-visitor data, no nightly reset.
- No separate fork or branch of the application, and no change in behavior when demo mode is off.
- A failure even if it works: a visitor changes what others see, sees something real about the owner or the host, or slows the owner's other services.

## Approaches

| Approach | Trade-off | Verdict |
|---|---|---|
| Demo mode in the application (`PMS_DEMO=1`, deny-by-default filter) | New code and tests; clear messages; holds for every route | **Chosen** |
| Reverse proxy allowing only GET and a few paths | No code; no proper messages; misses GETs that start work; easy to get wrong | Rejected |
| Reset the data every hour, changes allowed | Visitors see each other's vandalism; anyone can change the password | Rejected |

Hosting: the owner chose their own server over a separate VPS. It runs Linux with Docker and a panel whose Nginx does the reverse proxying; the owner runs anything that needs root. The isolation below is what compensates.

## Demo mode

Switch: `PMS_DEMO=1` in the environment, off by default, passed through the Compose file and the image entrypoint. It cannot be changed from the web.

### Sign-in

- The demo account is an administrator named `demo` with a published password (from `PMS_DEMO_PASSWORD`), no email worth protecting, no two-factor.
- No form (owner, 2026-12-23): whoever opens the site without a session is signed in as `demo` by the server, on `GET /login` and `/login/password`; no password travels to the browser. A browser that sends no session cookie back is redirected once to `/login?enter=1`, which signs in if the cookie has arrived and otherwise shows the filled form. A missing, disabled or two-factor `demo` account shows the ordinary page. The API and television pairing are unchanged; signing out leads straight back in.
- Sessions of anonymous traffic stay bounded: the account keeps the 5000 used last, one address opens at most 30 per 5 minutes (then the filled form), and session data is kept for a day (an hour without a sign-in).
- The per-username sign-in throttle does not apply to `demo` (strangers' wrong guesses must not lock visitors out). The per-address limit stays, raised to 60 per 5 minutes.

### What is refused

A global filter refuses **every method other than GET, HEAD and OPTIONS**, on web, API and stream paths, except:

- `POST login/password`, `POST logout`;
- `POST api/v1/playback`, `POST api/v1/playback/{id}/seek`, `DELETE api/v1/playback/{id}`;
- `POST stream/{token}/progress` — accepted and releases the stream, but saves no progress;
- for the TV app: `POST api/v1/devices/pair`, `POST api/v1/devices/pair/token`, `POST pair` (approval in the browser), `POST api/v1/auth/logout`, and `DELETE api/v1/devices/{id}` for the calling token's own device only. A paired television may only watch. `POST api/v1/devices` (name and password) stays refused.

Playback in demo mode is **Direct Play only**: a session that would remux or transcode is refused, whatever capabilities the client declares, so no visitor can start FFmpeg or fill the HLS cache.

It also refuses these GETs: live TMDB search (`admin/titles/{id}/match` with a query, `api/v1/admin/titles/{id}/search`) and the folder pickers (`libraries/new`, `libraries/{id}/folders/new`, `api/v1/libraries/browse`) — except that a page whose only purpose is a form may show the form if it can do so without listing the disk.

Pages that queue work or call outside services while being viewed (home, suggestions, people, TMDB poster proxies, import expiry) do not queue, call or write in demo mode; they show what is already stored.

Refusal: HTML gets a redirect back with the flash message; API and script requests get `403` problem JSON with code `demo_mode`. The message, in `en` and `ro`: "This is a public demo, so changes are turned off. It works once you install it on your own server."

### What is hidden

The demo instance holds only invented data, so most administration pages show it as it is. Replaced by a demo notice, because they describe the host or other visitors: server resources, storage and disk sizes, health details, job and scan error texts, the session, device and active-stream lists (web and API), and address or user-agent values anywhere. Paths under `/media` are inside the container and may show.

### What the interface does

- A banner on every page, sign-in included: demo, changes are off, link to the GitHub repository and to the media credits.
- Forms stay visible and submittable; the server's answer explains. Scripts that act on their own (update check, remote-control registration) do not run in demo mode. Watch parties and remote control are hidden.
- `noindex`.

### Jobs

In demo mode the scheduler queues no job that reaches the network (metadata refresh, change watch, update check, mail, notifications, subtitle search).

## Content

- About 50 titles, each with a TMDB entry: the Blender open movies and other Creative Commons shorts, then films that are in the public domain **both in the EU and in the US** (for the EU: every relevant author died more than 70 years ago), such as Méliès, Winsor McCay and Émile Cohl. This excludes Chaplin and much of early American comedy. Each file's source URL and license are recorded in a manifest in the repository; a title whose license cannot be shown is left out. If fewer than 50 pass, the set is smaller.
- Every file is MP4, H.264 (at most 720p) and AAC, so browsers play it directly and the server does no video work. About 1.5 Mbit/s. Target size for the set: 3–5 GB.
- A script reads the manifest, downloads, converts where needed (low priority, one core) and names the files so the scanner recognizes them. It never touches any other folder.

## Deployment and isolation

Order:

1. Publish a release with demo mode (commit, push, image).
2. On the server: a second Compose project, separate from any real installation — own name, volumes, network with a fixed subnet and local port. Its only media mount is the demo folder, read only. No host paths besides that, no Docker socket.
3. **Seeding**, with demo mode off and with the domain open to the owner's address only (sign-in needs HTTPS): create accounts, the library, scan, fetch metadata with the owner's TMDB token (entered by the owner), correct wrong matches, mark some titles watched or half-watched so the home page is alive.
4. Remove the TMDB token, turn demo mode on.
5. Publish: reverse proxy for the domain; request, connection and speed limits (about 3 Mbit/s per connection, a few connections per visitor, a ceiling for the whole site set from the real upload speed); real visitor addresses passed through (`PMS_TRUSTED_PROXIES`).

DNS: the record stays **proxied by Cloudflare** (owner's decision after the final review, 2026-12-24). Serving video through the proxy is restricted outside Cloudflare's paid services, and Cloudflare may limit it; *DNS only* avoids that but shows the server's address. The Nginx configuration works with both and takes the visitor's address from `CF-Connecting-IP` only when the connection comes from Cloudflare.

Isolation:

- Limits: about 1 CPU, 1 GB of memory, a process limit, `no-new-privileges`, small log rotation.
- Firewall: the demo container may answer requests but may **not open connections** to the local network, the host or the internet, over IPv4 or IPv6 (both forwarded traffic and traffic to the host itself), and its DNS points at a dead address so names cannot carry data out. The rules need root; they are supplied as a script that the owner reviews and runs, and are verified from inside the container after a reboot.
- Only the reverse proxy reaches the container port. The panel and other services are not touched.

Remaining risk, accepted by hosting on the owner's server: a flaw that escapes the container, or heavy traffic, affects that server and its connection.

## Testing

- Automated: with demo mode on, every registered non-GET route outside the allow list is refused (a test walks the route table, so a new route is covered by default); the listed GETs are refused or do nothing; playback works; progress is not saved. With demo mode off, nothing changes.
- On the server before announcing: sign in from outside, play several titles, try changes, confirm the container cannot reach the LAN, watch CPU and memory with several players.

## Left to the builder

Class names, where the notices are rendered, the manifest format, the exact title list.
