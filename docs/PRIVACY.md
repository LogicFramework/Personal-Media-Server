# Privacy: what a server stores and what leaves it

This page lists the personal data a Personal Media Server keeps, where it goes, how long it stays and what an administrator can do about it. It describes the software as built, not a legal opinion: whoever runs a server decides the purposes of the data and is responsible for them (see [Your duties as an administrator](#your-duties-as-an-administrator)). Technical detail: [DATABASE](DATABASE.md), [SECURITY](SECURITY.md), [DEPLOYMENT](DEPLOYMENT.md).

Every server is independent. There is no central service operated by the project: no account directory, no telemetry, no analytics, no remote fonts or CDNs, and the server sends nothing to the authors of the project. What your server sends to others is listed under [What leaves the server](#what-leaves-the-server).

## What a server stores

| Data | Why | Where | How long |
|---|---|---|---|
| E-mail address, display name, avatar, language, playback preferences, role, status (active or suspended), access expiry, limits | To sign you in and to apply what you may watch | `account_access`, `users`, `profiles` | Until the account is deleted |
| Password hash (administrators who use a password) | Sign-in | `auth_identities` | Until changed or the account is deleted |
| Sign-in codes: a keyed hash, the address, attempt count, expiry | Proving you own the address | `login_challenges` | Valid 15 minutes, single use; expired rows are removed at the next code request |
| App sign-in requests: codes (hashed), the requester's address and time | Showing the person who approves where the request came from | `native_authorizations` | About 10 minutes; removed at the next request |
| Invitations (address for named invitations, hashed link token, use count, expiry) and what each one granted | Admission by invitation | `invitations`, `invitation_redemptions`, `access_grants` | Kept as history until the administrator removes them |
| Browser sessions and device tokens (hashes only), device name and platform, last use | Staying signed in; listing and revoking devices | `web_sessions`, `refresh_tokens`, `devices`, `auth_identities` | A browser session lasts six months; an app stays signed in until you sign out, it is revoked or access ends |
| What you watched: position, watched state, number of plays, when each viewing started and ended, whether it was played in the browser or cast | Resume, *Continue watching*, history | `playback_progress`, `watch_history` | Until the account is deleted; history can be cleared |
| Favorites and watchlist | Personal lists | `favorites`, `watchlist_items` | Until removed |
| Requests for titles you typed | Telling the administrator what you would like | `title_requests` | Until the administrator removes them |
| Notification targets: kind, host, the address, ntfy topic, token and signing secret (encrypted), the news chosen and the last delivery's outcome | Sending news the administrator asked for | `notification_targets` | Until the administrator removes them |
| Watch history imports: the old server's kind and host, its address and key (encrypted, only while the import runs, at most an hour after its last step), its user names, which account each went to, and counts with the titles not found | Moving to this server from Jellyfin, Emby or Plex | `watch_imports` (the imported state itself is in `playback_progress`) | The key until the import ends; the rest 90 days |
| Audit events: who did what (sign-ins and failures, administrator changes, revocations), with the **IP address** | Security and accountability | `audit_events` | Pruned after 90 days |
| Playback sessions: what is being streamed to which account, from which device | Enforcing stream limits, protecting media | `playback_sessions` | Ended sessions are pruned after 3 days |
| Web server access log: time, **IP address**, requested path (stream tokens and picture addresses are redacted), browser identification | Diagnosing problems | Container log | Docker keeps three files of 10 MB, then overwrites the oldest |
| Application log files (errors, failed jobs; never passwords or tokens) | Diagnosing problems | `writable/logs` | 30 days |
| Backups of the above | Recovery | The `backups` volume or `PMS_BACKUP_PATH` | The newest 14, one per day |

What is **not** kept: passwords and tokens in clear text, sign-in codes in clear text, the SMTP password and CAPTCHA secret in clear text (they are encrypted with the installation key and never shown again), and your media files. The server never writes to the media folder.

Backups hold the same data as the database, including e-mail addresses and watch history. They leave out devices, pairing codes and device tokens. Treat them like the database, and keep them no longer than needed: a restored backup brings back what was deleted after it was made.

## What leaves the server

| To | What is sent | When | Why |
|---|---|---|---|
| **The administrator's mail server** (SMTP) | The recipient address and the message: sign-in codes, invitations | When a code or invitation is sent | Proving ownership of an address |
| **Google reCAPTCHA** | In the browser: the challenge runs in the page and Google sees the visitor's browser and address. From the server: the response token and the visitor's IP address (`siteverify`) | At sign-in, if the administrator set up reCAPTCHA | Keeping bots out. Without keys the server reports no CAPTCHA and sends nothing |
| **TMDB** (`api.themoviedb.org`, `image.tmdb.org`) | Title names and years searched, and picture requests, sent by the server, never by the browser; for *Discover*, the TMDB ids of titles a member liked or wants, of titles that may be suggested to a member with an age limit (for their ratings), and of the people they watch most | When a library is scanned or metadata is refreshed, and when suggestions are built, if a TMDB token is set | Posters, summaries, genres and cast. The member's data is not sent |
| **GitHub** (`api.github.com`) | A request for the latest revision of the project's public repository, with no account data (the server's IP address is visible to GitHub) | Once a day | The notice of a new version. `PMS_UPDATE_REPO` points it at a fork |
| **Subtitle provider** (SubDL and Subs.ro, when the administrator configured them) | Title and language searched, sent by the server | When a subtitle is searched | Finding subtitles |
| **ntfy servers and webhook addresses the administrator added** (*Administration → Integrations*) | Titles and years of new movies and episodes with season and episode numbers, the text of a new title request, the number of a newer version, and links to this server's pages (which still ask for a sign-in). Never who watched, requested or owns anything, and no e-mail address | Only if the administrator added a target, for the kinds of news it chose | Hearing of new titles without opening the site |
| **The Jellyfin, Emby or Plex server the administrator typed** (*Administration → Import*) | Its API key or token, in a header, and requests for its users and their played and started movies and episodes; nothing of this server's data is sent | Only while an administrator connects, previews or imports | Bringing watch history along when moving to this server |
| **Google Cast** (`www.gstatic.com`, and the Cast device) | In the browser: the Cast script is loaded from Google; the device receives a signed stream address | Only if the administrator switched Cast on | Casting to a television |

The server contacts nothing else on its own. In particular there is no advertising, no analytics and no sharing with other Personal Media Servers.

## Your rights, and what an administrator can do

Members can ask the administrator to show, correct or delete their data. With the web interface or the administration API an administrator can:

- correct a member's e-mail address and display name, suspend a member, end every session and device, and set an access expiry;
- delete an account, which removes its profile, watch state, history, favorites, watchlist, requests, sessions and devices (audit events keep the event name and address for up to 90 days);
- clear a member's watch history.

A member can end their own sessions and remove their own devices from the account page.

## Your duties as an administrator

If you give people outside your own household an account on your server, you are in practice the one who decides why and how their data is processed. Depending on where you live, that can bring obligations such as the ones of the EU General Data Protection Regulation. This is not legal advice; ask someone who is qualified if unsure. The usual points are:

1. **Tell the people you invite** what is kept and who receives it. The notice below can be copied.
2. **Keep only what you need.** Delete accounts that are no longer used; do not keep old backups longer than necessary.
3. **Protect the server:** HTTPS, a strong administrator password, current updates, access to the host limited to you.
4. **Know the third parties** you switch on (mail server, reCAPTCHA, TMDB, Cast, an ntfy server or webhook) and read their terms.
5. **Be able to answer a request** to see or delete someone's data (see the list above).
6. **Respect copyright.** Serving files to people outside your household can count as making them available to the public in some countries. The project does not host or provide any media and does not help to get it.

## A notice to give your members

Copy, adjust and send with the invitation. Replace the bracketed parts.

> **Privacy notice for [server name]**
>
> [Your name] runs this media server. To let you in, the server stores your e-mail address and the name you choose, and which libraries you may watch. While you use it, it stores what you watched and where you stopped, your favorites and your watchlist, and the devices you are signed in on. It also records sign-ins and administrator actions, with the IP address, for up to 90 days, and its web server log keeps your IP address and the pages you open for a short time.
>
> Your e-mail address goes to [the mail service used] to send you codes. [If reCAPTCHA is used: When you sign in, Google reCAPTCHA checks that you are not a robot and receives your IP address.] [If Cast is on: If you cast, your browser loads a script from Google.] Titles of the library are looked up at TMDB by the server; nothing about you is sent there.
>
> Nothing is sold or shared for advertising. You can ask me to show or delete your data, or to remove your account, at [contact]. You can sign out any device from your account page.

## Open points (validate)

- Sign-in records of the account system (`auth_logins`, with IP address and browser identification) have no automatic pruning yet.
- Rows of devices ended without signing out (password change, disabled account, 90 days unused) stay in the database, unlisted, and are not pruned yet.
- The retention of the Docker container log depends on the host's Docker settings; the figure above is that of `compose.prod.yaml`.
