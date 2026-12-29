# Easy install and first-run assistant — design

Status: approved by the owner on 2026-12-29.

## Intent

Somebody who has Docker and a folder of films gets a working server by pasting one line into a terminal and then following pages in the browser. They never create a file by hand, never copy a code out of a second command, and never have to guess which administration page comes next. The owner asked for a professional, production-quality and easy result; app catalogs (Unraid, CasaOS and others) come afterwards as their own project and depend on this one.

## Goals

- One command installs the published image on Linux, macOS and Windows: no git, no build.
- The command ends with one link that opens the first page of the assistant with the setup code already in it.
- The browser leads through everything that is left: administrator, library, TMDB, other devices, result.
- Running the command again updates the server and keeps every answer.
- The manual path (a Compose file written by hand, a catalog template later) reaches the same assistant without running a second command.

## Non-goals and anti-goals

- No graphical installer program, no installing Docker for the user, no native (non-Docker) path (ADR-19).
- The one-button update stays a feature of the source installation; the image installation updates by running the command again. Bringing the button to the image path is a later piece of work.
- App catalog templates are not part of this design.
- A failure even if it works: somebody on the network takes over a fresh server before its owner (so the setup code stays); the installer changes anything outside its own folder; the assistant becomes a second copy of the administration pages that drifts from them; a setting is asked twice.

## Approaches

| Approach | Trade-off | Verdict |
|---|---|---|
| One-line installer on the published image, plus an assistant in the browser | Two shell scripts to keep in step, new pages and tests; the shortest path for the user | **Chosen** (owner, 2026-12-29) |
| Assistant in the browser only, Compose file still written by hand | No scripts; the hardest part for a newcomer (files, ports, HTTPS) stays | Rejected as the whole answer; it is the second half of the chosen one |
| Graphical installer for Windows and macOS | Still needs Docker; code signing costs money; much to maintain | Rejected |
| Catalog templates first | One click for NAS users, but a template cannot run commands, so it needs the assistant first | Later |

## What exists today

- `install.sh` and `install.ps1` in the repository root install **from source**: they need a clone, build the image for several minutes, ask for the media folder and whether other devices should reach the server, pick free ports, write `.env`, and print the address and the setup code.
- `compose.image.yaml` runs the published image but binds to this computer only and passes none of the HTTPS settings (`PMS_BIND`, `PMS_HTTPS_PORT`, `PMS_TLS_DOMAIN`, `PMS_TLS_INTERNAL`, `PMS_BASE_URL`) that `compose.prod.yaml` has. The README tells the user to create it and `.env` by hand.
- `GET/POST /setup` (Identity) creates the first administrator with the setup code, which only `pms-spark pms:setup:code` prints. The container log deliberately does not contain it. After the account is created the browser goes to `/`.
- `/admin/setup` (Admin, `SetupChecklist`) lists what is left — media folders, a library, the worker, TMDB, the health check — with links to the pages that do each step, and holds the TMDB token form.
- With the server's own certificate authority (home network HTTPS), the root certificate is copied out with `docker compose cp` and installed on each device by hand.
- The project site (`site/`, served at `personal-media.com` by `pages.yml`) is static.

## Part 1: the installer

### The command

```
curl -fsSL https://personal-media.com/install.sh | bash
```

```
irm https://personal-media.com/install.ps1 | iex
```

The scripts live in `site/` so that the site serves them; the README and the site show these two lines as the quick start. The source installers in the repository root stay as they are, described as the way for people who want to build the image themselves.

### What it does

1. Checks that Docker, the Compose plugin and a running daemon are there; otherwise stops with the link to Docker's own instructions.
2. Uses the folder `pms` in the user's home (`PMS_DIR` overrides it). If that folder already has a `.env`, this is an update: nothing is asked again. If a `pms-server` Compose project already runs from another folder (a source installation, or one made by hand), the installer stops and names that folder: it never takes over an existing installation, because both Compose files share the project and volume names.
3. Asks for the media folder (must exist; the same character rules as today), then whether phones, TVs and other computers on the network should reach the server, with this computer's network address offered as the default — the same two questions and the same `.env` keys as the source installer. Because the script arrives through a pipe, questions are read from the terminal device; without a terminal the answers must come from the environment (`PMS_MEDIA_PATH`, `PMS_LAN=yes|no`, `PMS_TLS_DOMAIN`), and a missing media folder is an error. An answer given in the environment always wins over what `.env` says: `PMS_LAN=yes` on an installation saved as "this computer only" turns network access on (address, port, certificate keys), and `PMS_LAN=no` turns it off. When the script runs over SSH (`SSH_CONNECTION` is set), the default answer to the network question is yes, because the browser is on another computer.
4. Picks free ports as today (7890, then upward; 443 or 8443 upward for HTTPS).
5. Finds the release to install: the newest one, pre-releases included (every `0.*` release is marked as a pre-release, so GitHub's "latest" address finds none; the public releases API without a token is used, as the source installer already does for its check), or the one given in `PMS_VERSION`. A release older than the first one that contains this design is refused with a message. Downloads that release's `compose.image.yaml` into the folder as `compose.yaml` and writes `.env` with mode 600, with `PMS_VERSION` set to that release so that the image and the Compose file always match. On an update both are moved to the new release and the rest of `.env` is kept. The user's own changes (a GPU device, another mount) belong in `compose.override.yaml`, which Compose reads by itself and the installer never touches; the summary says so.
6. Runs `docker compose pull` and `up -d --wait`. If the start fails, prints the end of the container log and stops with a non-zero status.
7. Prints the summary box the source installer prints today (address, administration, version, reachable from, how to update, health check lines). On a fresh server the address is the setup link (below). For home-network HTTPS it adds one line saying that the assistant explains the certificate.

The installer writes only inside its folder and talks only to GitHub (the Compose file) and the image registry. It adds no cron line and no service.

### Compose file

`compose.image.yaml` gains what `compose.prod.yaml` has for the network: the bind address, the HTTPS port mapping, and the `PMS_BASE_URL`, `PMS_HTTPS_PORT`, `PMS_TLS_DOMAIN`, `PMS_TLS_INTERNAL` variables, with the same defaults (this computer only, no TLS), and the optional `env_file` entry, so that other settings in `.env` reach the container. A hand-written installation that sets none of them behaves as today.

### The setup link

On a server with no account, the installer asks the container for the code and prints

```
http://localhost:7890/setup#code=xxxx-xxxx-xxxx-xxxx
```

The code is in the fragment, which browsers do not send to the server, so it reaches no access log or proxy. A small script on the setup page moves it into the code field and removes it from the address bar. The link uses the address the owner will use: the network address when network access is on, otherwise `localhost`. With the server's own certificate the browser warns once before the page opens; the installer says so next to the link, and step 4 of the assistant removes the warning for good. When network access is off and the script runs over SSH, it also prints the `ssh -L` line that makes the `localhost` link work from the other computer. Creating the first account from another computer was already possible for whoever has the code; nothing about that changes.

### Manual and catalog installations

At a start with no account, the container log prints the code and the path `/setup#code=…` once, after "PMS is ready" (the container does not know its outside address when none is configured, so it prints the full link only when `PMS_BASE_URL` or `PMS_TLS_DOMAIN` is set). This reverses today's rule that the code never reaches the log (my call; reason: a template or a hand-written Compose file cannot run a second command, and the code is useless the moment the administrator exists — the file is deleted then). `docs/SECURITY.md` records the change and its limit: whoever can read the container log before the first account is created can create it, which was already true of anyone who could run `docker compose exec`. `pms:setup:code` stays.

## Part 2: the assistant

A sequence of pages at `/welcome`, for administrators, shown automatically after the first administrator is created and until it is finished or dismissed. Each page has one task, a progress line ("Step 2 of 5"), *Back*, and — on optional steps — *Skip*. It resumes at the first step that is not done.

| Step | Page | Done when |
|---|---|---|
| 1. Administrator | The existing `/setup`, code filled from the link | An account exists |
| 2. Library | The folder picker of the *New library* page (mounted folders and their subfolders, so `Movies` and `Shows` inside one mounted folder become two libraries); a name; movies or shows. Creates the library, starts its scan, lists the libraries made so far and offers *Add another* next to *Continue* | At least one library exists |
| 3. Posters and details | The TMDB token field, with the link to the page where the free token is made and two sentences on how. Optional | A token is saved, or skipped |
| 4. Other devices | What is true now, in words: "this computer only", "home network with the server's own certificate" or "public address". For the own certificate: a button that downloads the root certificate, and the per-device instructions from `docs/DEPLOYMENT.md` as collapsible sections, including what does not work (most TVs, Cast). For "this computer only": the one command that turns it on (run the installer again with `PMS_LAN=yes`). Informational; nothing is changed from the browser | Seen |
| 5. Ready | The scan's progress as it runs, the health check's warnings and failures with their advice, and three links: open the library, invite people (mail settings), administration | *Finish* pressed |

Rules:

- The assistant adds no second implementation: step 2 calls the library service the *New library* page calls, step 3 the `TmdbSetup` service, step 5 reads `HealthReports` and the scan progress the administration already shows. `SetupChecklist` gains the "finished or dismissed" state and decides the step to resume at.
- `/admin/setup` stays as the checklist; it gains a link "Run the assistant again". Until the assistant is finished (step 5) or dismissed, an administrator who signs in lands on `/welcome` at the step to resume; a *Do this later* link on every step dismisses it for good.
- A server with no media folder mounted (hand-written Compose file gone wrong) shows, at step 2, what is missing and the `.env` line that fixes it, instead of an empty list.
- All text through `lang()`, English and Romanian. Bootstrap 5, no new dependency. Demo mode refuses the writing steps like any other form.
- The root certificate download is an administrator-only route that serves the public certificate file from the Caddy data folder; it returns 404 when the server does not use its own authority. PHP-FPM reads the file where Caddy writes it: both run as `www-data` (found on 2026-12-29 in `docker/aio/supervisord.conf`); the download on a running installation is still to be tried **(validate)**.

## Documents

README quick start becomes the one command plus "then follow the pages"; the hand-written Compose path moves under it as the manual way. `docs/DEPLOYMENT.md` (published image, home-network HTTPS), `docs/SECURITY.md` (setup code in the log, the fragment link, the certificate route), `docs/UI-UX.md` (the assistant), `docs/API.md` if a route is listed there, the site's install section, `CHANGELOG.md`, `TASKS.md`.

## Tests

- Setup: the page takes the code from the fragment; the log line appears only while no account exists.
- Assistant: authorization (administrators only; members and signed-out visitors refused), the resume step for each combination of done steps, skip and dismiss, the library step creating a library and queuing its scan, the certificate route (404 without the own authority, administrators only).
- Installer: a script check (`bash -n`, ShellCheck where available) and a dry-run mode (`PMS_DRY_RUN=1` prints the `.env` and the commands instead of running them) that a test runs for: fresh install with and without network access, update with an existing `.env`, no terminal with and without the environment answers. The PowerShell script gets the same dry run.

## Left to the builder

- The exact wording and layout of the pages, within `docs/UI-UX.md`.
- How the scan progress is refreshed on step 5 (the mechanism the administration already uses).
- Where the "finished or dismissed" state is stored (the existing settings store).
