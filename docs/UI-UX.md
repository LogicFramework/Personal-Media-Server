# UI / UX

## Principles

- An immersive, streaming-style presentation of a library you already own (owner's decision, 2026-12-05): a slider of up to five featured titles on Home (owner's decision, 2026-12-14) and short horizontal rows.
- Not a discovery feed: nothing plays by itself, no autoplaying previews or trailers, no recommendation rows, no endless carousels. The Home slider moves on by itself every 8 seconds (owner's decision, 2026-12-21), holding still under the mouse, with keyboard focus, after its stop button or when the system asks for less motion; a row holds at most 20 titles with a way to the full list.
- Designed for the phone first: it is the remote control for the television. Larger screens get the same interface with more columns.
- Resume playback in one click; start any known title in three or fewer.
- Predictable: filters, sort and view are reflected in the URL and survive back navigation.
- Bootstrap 5.3 with a small theme layer; vanilla JavaScript modules; no build step.

## Visual style

| Element | Decision |
|---|---|
| Colors | Graphite surfaces with one amber accent; both defined as CSS variables in `public/assets/css/app.css` |
| Evening look (owner's decision, 2026-12-11) | The picture of the title on show is blurred behind the page (`.pms-ambient`, filled by the `ambient` section of the layout; a soft glow without a picture), headings of the featured title and sections use a light weight, buttons and the active menu entry are pills, panels and the bottom bar are frosted. Nothing changes by itself: the picture is the one of the title the page is about. No script and no extra download beyond the picture already shown |
| Themes | Dark by default, light available |
| Typography | System fonts; nothing is downloaded |
| Icons | Own SVG sprite, `public/assets/icons.svg`; no icon library |
| Artwork | Fixed 2:3 posters and 16:9 featured art (in the light theme with a hairline edge, so a pale poster does not melt into the page); a flat colored tile with the title's name stands in when there is none, its color taken from the name so a title has the same one in every row and list (`art_tone()`) |

## Navigation

Desktop: top bar — Home · Movies · TV Shows · Collections · search · account menu (name, Account, Servers, Libraries, Admin, sign out). Beside the navigation the mark alone stands for the server's name below 1200 px. There are no profiles: one account has one identity.
Mobile: bottom bar — Home · Movies · Shows · Sets (collections) · Search.
Mid-size screens (768–1399 px): the header keeps to one line (owner's decision, 2026-12-21, also for 1200–1399 px). The mark stands for the server's name, the activity indicator is its dot and the account button its avatar; below 992 px *Calendar* moves to the account menu and *TV Shows* and *Collections* use the bottom bar's short names. Links that still do not fit scroll sideways inside the header; the page never becomes wider than the window.

```
Sign in (email → six-digit code) → Home
Invitation link → email → code → Home
Home → title → player
Movies / Shows → filter / sort → title → player
Show → season → episode → player
```

## Screens

| Screen | Content |
|---|---|
| Sign in | Email, then the six-digit code sent to it (`/login`, `/login/code`), with the CAPTCHA only when the administrator set keys. Administrators have a link to a password form (`/login/password`). No page says whether an address belongs to anyone, and none shows catalog information. |
| Invitation | `/invite/{token}`: shows the server name, what the invitation covers and until when, never signs anyone in; the person confirms their email with a code first. |
| App approval | `/app-signin`: a signed-in person approves or refuses an app that started a browser-assisted sign-in; the page names the app and the server. |
| Recovery | `/recover/{token}`: the one-time address printed on the host by `pms:admin:recovery`; needs neither mail nor CAPTCHA and works once within 15 minutes. |
| Home | Slider of up to five featured titles: first what is in progress (resumed in one tap), then the newest additions, a show once. The design is the owner's choice out of six (2026-12-21): the picture is the ground of the slide, whole and as large as the slide can hold, never cut or stretched; where the slide is wider than the picture it takes the whole height at the far end, where it is narrower the whole width at the top, and a cover stands in for a missing backdrop. A fade of the slide's colour lies over the picture towards the start and along the bottom, and the name, the facts, the description and the buttons stand at the bottom of the start. From 992 px they stand partly on the picture; on a phone and a tablet the picture keeps the top of the slide and they stand under it. All slides have one height. One title fades into the next every 8 seconds (stop button; still under the mouse, with keyboard focus, in a hidden tab or for reduced motion). Under the slider: the arrows, one name for each title (a bare bar on a phone) with a bar that fills during the 8 seconds, and the stop button; the arrow keys, Home, End and a swipe move it too (`modules/Browse/Views/slide.php`, `public/assets/css/hero-slider.css`). Below it rows: *Continue and next up*; *Episodes you have not watched* (the next episode to watch of the newest shows that have one, one card per show, leaving out shows already in *Continue and next up*); *Movies you have not watched* (movies not started, newest first); *Recently added*; for administrators only, *Aired but not on the server* (shows with aired episodes that have no file, the newest gap first, each card saying how many are missing and from which episode, linking to *Missing episodes* in the administration); then one row for each of the six most common genres (movies and shows, newest first, at least four titles; the heading is the genre and links to the movie and show lists filtered by it). A row's scroll bar shows only while the row is in use, thin and in the colors of the page. A row's links stand on the line of its heading, with an arrow: *See all* where there is one list to open, *Movies* and *Shows* where there are two. |
| Movies / Shows | A *Recently added* row, then the whole collection: toolbar (search, *Unwatched*, *Surprise me*, filter sheet with genre, year and sort, grid/list toggle, count) and a grid with numbered pagination. |
| List view | Dense rows: small poster, title, year, duration, resolution, watch state, quick play. |
| Grid view | Posters with title, year, state badge and progress bar. A show's badge says what it counts (*61 to watch*). |
| Movie detail | Wide art, title and facts, large *Play on TV* button, play here, watched, version/audio/subtitle choice, overview, cast. From TMDB, where it has them: the title as its logo in the place of the text (the backdrop fades sooner behind it and the logo carries a dark edge, so a pale logo reads on a pale picture), the tagline (small and subdued, under the name), *Trailer* and *IMDb* (plain links that open in a new tab; nothing of another site is loaded), the country and original language, photographs of the leading actors (an initial for the others) whose names lead to their page, and *More like this*: the titles on this server TMDB recommends beside it. A reader whose language is not the server's metadata language sees the summary, tagline and episode names in their own where TMDB has a translation. |
| Person | `/people/{id}`: photograph, what they are credited as, birth and death dates and place, biography (in the reader's language, else the titles', else English, else any), fetched from TMDB on the first visit: until it is there a spinner says *Downloading the biography and the other movies and shows from TMDB…*, and the page puts them in place as soon as they arrive, without reloading (after 90 seconds it says that TMDB is not answering), and the movies and shows on this server that credit them, with the characters played. Only titles the account may see; none means no page. Under them, the other movies and shows TMDB credits the person in (owner's decision, 2026-12-21: a person's work is a fact about them, not a recommendation): *Also acted in*, *Also directed* and *Also wrote*, movies and TV shows apart, the newest first, each with its cover, year, the number of episodes and the character. Left out for an actor: news and talk shows, appearances as themselves and archive footage. A title that is on this server and that the account may see carries the mark *On this server* and leads to its page; every other card leads nowhere, and a note says the lists come from TMDB. The covers come from this server's cache, never from TMDB to the browser. Beside the name, links to the person's pages on TMDB and IMDb. |
| Show detail | As a movie's, and under the facts what the show is doing: *Still running*, *Ended* or *Canceled*, its network and the date of the next episode. Header, season selector, episode list with state and progress, *Play next*. Beside the season tabs (the lit tab is the season's heading), two picture buttons for *List / Grid*, one button that names the order in use (*Newest first* or *Oldest first*) and turns it round, and the season's mark; on a phone they wrap under the tabs. An episode's files (versions, subtitle search, correction) open under its row from a "⋯" button beside its watched mark. The choice of view and order is kept for the person (on the profile, so on every device) and used on every show; the default is a list, newest first. An aired episode of the season without a file is tagged *Not on the server*: one whose file is gone keeps its row without play, and one never on the server gets a dimmed row in its place with its name and air date (from TMDB, as on *Missing episodes*). |
| Movies, TV Shows: language | Among *Filters and sorting*, *Original language* (shown when the library holds more than one): the language a title was made in, by its name in the reader's language. |
| Collections | A collection page ends with *Not on the server*: the released parts TMDB lists that no library has a file of, with their year. A grid of poster cards, one per collection, with the number of movies the libraries hold and, once something was watched, how many are left (a check badge when all are watched), a name filter and numbered pages. A collection page has its poster and backdrop, the description, *Play next* or *Resume* for the first movie not watched to the end, and the movies in release order as quick-play cards. Only movies with a file in a library the account may see are listed; nothing marks the missing parts. A movie page links to its collection (*Part of: …*). |
| Calendar | Episodes that air in the next 30 days (TMDB air dates, the same data as *Missing episodes*), grouped by day (*Today*, *Tomorrow*, then the weekday and date), each with the show poster, name, episode code and title. By default only shows the profile has started; *All shows* lists every show on the server the account may see. In the top navigation; on phones in the profile menu. No calendar feed to subscribe to (decided 2026-12-18). |
| TV mode | For a television browser driven by a remote. On when the browser names itself as a television (Google TV, Android TV, Fire TV, Tizen, webOS, Bravia, HbbTV; **(validate)** on each device) or when *TV mode* is switched on in the profile menu, which wins either way (cookie `pms_tv`). The arrow keys move the focus to the nearest control in that direction (left and right stay in the row; up and down go to the next row, never past it, and there to the control in the same column or the nearest one beside), Enter presses it, Back (or Escape, Backspace outside a field) goes to the previous page; the focus starts on the first control of the page. Text and posters are larger, the focused one has a thick accent outline and grows a little, and the bottom bar of phones is not shown. On the player, with nothing chosen, left and right seek 10 s and Down brings the focus to the control bar (the television's own buttons set the volume); from there the arrows move between the controls like on any page, left and right on the seek bar seek, and Up to the picture gives the arrows back to seeking. Its audio, subtitle and speed menus are rows of buttons instead of drop-down lists, which many television browsers cannot open; left and right move along a row. Every focus is shown, also the one a page sets when it opens. |
| Notifications | A bell in the header, beside the theme button, on every page of a signed-in person (phones included), with the number of unread notifications (99+ above that; the button's name says it for screen readers). It opens a menu with the list; without JavaScript it is a link to `/notifications`, the same list as a page. What is listed: a new movie, the new episodes of a show (one entry per show and day, naming the episodes), and for administrators a newer version of the server (*Version v0.4.0 is available*, leading to *Update*). Only titles the person may see now, and only the last 30 days, newest first, at most 30 entries. An unread entry has an amber dot, the word *Unread* for screen readers and a check button that marks it read; opening an entry marks it read too; *Mark all as read* marks everything. Read state is the person's own, on every device. |
| Search | Results as you type (debounced), grouped by Collections, Movies, Shows, Episodes, People. |
| History | What the profile watched, newest first (`/history`, from the home page). |
| Player | See below. |
| Libraries | From the account menu: own, shared and (administrators) server libraries. A library page shows file counts, the last scan, up to 100 files, folders, settings, sharing and deletion; people it is only shared with see files and status. Folders are chosen in a picker, never typed; the name of a new library starts as the chosen folder's name and can be changed. A new library and a folder added to one are scanned at once (the periodic file checks and intro search wait behind such a scan). |
| Admin | Libraries, folder access per account, Review queue, Jobs and scans, Streams, Users, Settings, Health, and the pages below. |
| Admin: Disk space | `/admin/storage`, under Content: the 100 movies and shows whose present files take most room, largest first, with library, size (a file shared by several episodes counts once), number of files and how many profiles watched it to the end (a show: every episode that has a file), out of all profiles; *Watched by everyone* narrows the list. Read-only: the administrator removes files from the media folder by hand (rule 1). |
| Admin: Invitations | `/admin/invitations`: a form in three steps. 1) Choose *Email invitation* (named, one recipient, one use) or *Shareable link*; what is shared (*All libraries, including future ones*, or chosen libraries plus individual movies, series and collections found by searching); validity (24 hours, 7 days default, 30 days, never); uses of a link (1 default, 5, 10, another number, unlimited); an optional access end date; optional member limits (simultaneous streams, devices, highest video height, transcoding and original download, both off by default). 2) A review page that lists exactly what will be shared, the recipient, validity, uses and limits, and says that opening the link never signs anyone in. 3) The result: an email invitation is sent (a failed message shows the cause and the link to copy); a link is shown once in a read-only field with *Copy*. Below, the invitations with state (active, expired, used up, revoked), uses and remaining, expiry, who accepted and when, *Send again* (new link, the old one stops) and *Revoke*. |
| Admin: Members | `/admin/members`: email, role, state (active, suspended, expired), access end, last web session. A member's page shows what the account can reach now and every grant with its own *Revoke this grant*, *Revoke all grants*, *Suspend member* and *Restore member* (a link can never restore suspended access), limits and access end, and the sessions and devices with *Sign out*. Members are never created here and no page sets a password for them. Changes ask for the administrator's password when it was not entered recently. |
| Admin: Mail and security | `/admin/mail`: SMTP (server, port, encryption, user, password that is never shown again, sender), *Send a test message* with a cause for each failure and the last failure, what data goes to the mail server, reCAPTCHA keys with a readiness note (localhost, home network, a numeric address that reCAPTCHA cannot use, public domain) and what goes to Google, a note that without keys the server reports no CAPTCHA, the server name, the instance id (not secret, not proof of identity) and the host-only recovery command. |
| Connect a device | `/pair`, the address a television shows: type its code, see its name and platform with a warning that it will see the account's libraries, then *Approve* or *Refuse*. Signed out, the visit returns here after signing in. No profile needed. |
| My lists | `/lists`, in the account menu: a form to create a list, the person's lists (with how many titles and how many people they are shared with) and the lists others shared with them (with the owner). A list page shows its titles in the owner's order; the owner moves them up and down, takes them off, renames the list, ticks the accounts that may read it and deletes it (asked first; the titles stay). A reader sees only the titles their own libraries hold. On a movie or show page, *Lists* names the lists that hold it (each with a remove button), adds it to another and makes a new list with it. |
| My statistics | `/statistics`, in the account menu; *Administration → Statistics* (`/admin/statistics`, under Activity) shows the same for everyone, with the hours of each person. Year links; the year in numbers (hours, viewings, watched to the end, shows, movies, the most watched); hours by month over the last 12 months; the most watched shows and movies (10 each, linked while the reader can open them); favourite genres and original languages (by viewings, from TMDB); browser against Cast. Every chart is a table with a caption, the numbers in cells and a bar drawn beside them (SVG, theme colours), so a screen reader reads the figures. A viewing is a row of the history (reports at most 30 minutes apart), lasting from its first report to its last, so a short pause inside it counts as watching; an episode counts for its show; a deleted title still counts under its last name, without a link; months are UTC. |
| Account | `/account`: *Your details* (display name, avatar, language, audio and subtitle language, subtitle mode, library view, autoplay), an administrator's password change (members have no password), *Where you are signed in* (browsers, apps and televisions with last use, *Sign out* each, *Sign out everywhere else*), and the account's devices with removal. The administrator's page of a user lists devices too; removal there asks for the password. |
| Servers | `/servers`: a list of servers kept in this browser only (`localStorage`, one key; only name, address and which one is selected). Add a server by https address (http only for localhost and home-network names; no credentials, path, query or fragment), switch, rename, remove. Removing a shortcut does not sign out of that server; the page offers to open it to sign out there. Each server is independent: per-address browser storage, sign-in at each, nothing shared. The page explains reaching a server by the administrator's HTTPS domain or VPN (a VPN does not replace checking the address; the server never opens ports itself). Nothing is passed from one server to another. |
| About | Version, licenses, TMDB logo and notice. For administrators, the update panel: it checks GitHub as soon as the page opens (unless the checks are off) with a spinner and *Checking GitHub for a newer version…*, *Check for updates* checks again in place, and an update under way shows a spinner with *waiting for the update script* or *updating*, then *the server is restarting*, then the result, without reloading. The same panel is on *Administration > Updates*. |

*Surprise me* opens a random unwatched title among those matching the current filters (BRW-07).

The Movies list keeps listing every part of a collection as a movie of its own (BRW-08): a collection is another way in, not a replacement, so a movie is found the same way whether or not TMDB knows a series for it. Collections come from TMDB; a movie it puts in none, or that a person left without a record, appears only in Movies.

Admin is built as pages under the account menu with a row of section links: Overview, Accounts, Libraries, Folder access, Streams, Jobs and scans, Settings, Health. Destructive forms are folded away and ask for the password when it was not entered recently. The Review queue is the *Review queue* section, with the pages described [below](#review-queue-manual-correction).

**Scan button.** Whoever sets up libraries has a refresh button in the header of every page: one press queues a scan of every enabled library that person manages (the same as *Scan all now* on the libraries page) and returns to the page it was pressed on, with the usual message. The activity indicator then shows the scan.

**Administration menu.** Every administration page carries the same menu, grouped as General, People, Content, Activity and System, with the page in view marked. From 992 px up it is a sidebar on the left that stays in view (it scrolls by itself when taller than the window); below that it is one button, showing the current section, that unfolds the menu. It is the same markup in both cases (`modules/Admin/Views/nav.php`), so a page that includes it needs nothing else; the pages of other modules that belong to the administration (folder access, review and correction) include it with their section. A number beside an entry says what needs a look (failed jobs, failed health checks, an open setup). The *Overview* has five cards that link to their pages, a *Needs attention* list (open setup, failed jobs, failed or missing health checks, or "nothing needs your attention") and quick actions (*Invite someone*, *Scan all now*, *Check now*).

**Server activity.** An administrator always sees what the server does in the background: a small indicator in the header (a pulsing dot with the running job and its percentage and the number waiting; nothing at all while the server is idle, so the header stays free; a warning when the job worker, scheduler or stream supervisor is not running or a running job has not reported for 90 seconds). On a phone it is the dot alone, its text kept for screen readers. It links to *Jobs and scans*, whose top panel refreshes every 3 seconds (10 when idle, paused while the tab is hidden): processes, running jobs with a progress bar and time since the last sign of life, waiting jobs by kind (a scan also says which part it is in, for example "reading file 340 of 1017"), recently finished jobs, and per library the files found, read, recognized, to review, unreadable and missing. The server renders every text; the script only asks again.

Built (T5.1 to T5.5): Home, Movies and Shows, movie and show pages, search and history, and About, reached from the profile menu. Where they differ from the table above:

- *Unwatched* is a state choice (any, unwatched, in progress, watched) beside the search field; library, genre, year, sort and order sit in a folding *Filters and sorting* section at every width. *Apply* is there for browsers without JavaScript; with it the results follow each change and the button is hidden.
- The *Recently added* row stands above a list only while it has more than one page and nothing is filtered.
- Cards that play at once (the Home rows) play from the picture; the name below leads to the title's page. There are no text links under a card. *Surprise me* offers only titles with a file that can be played.
- A movie page has *Play* or *Resume* for the browser player. *Play on TV* is offered in the player ([Casting](#casting)), not here, and audio and subtitles are chosen in the player. Cast members show initials, not portraits, and lead to a search for the name. Files are listed with a play button each. The player of an episode has *Previous episode* and *Next episode* buttons beside the play button, shown only when such an episode is in the library.
- *Select* on the movie and show lists puts a checkbox on every card (the grid, one page of 60 at a time) with *Select all on this page*, *Mark as watched* and *Mark as unwatched*; the filters stay, so one can narrow first.
- On title pages the poster and name overlap the faded backdrop and the main actions share one row. Episodes are compact rows: play (or the still) on the left, name, length and progress, the watched mark on the right; files fold under each.
- A show page lists the newest first (latest season open, specials last, last episode on top), plays what comes next, switches seasons with links, and marks an episode, a season or the show watched or unwatched.
- The lists also filter by resolution, audio language and subtitle language; one file must match all of them. *Continue and next up* cards have a "⋯" menu beside the name with *Details* and *Mark as unwatched*: the movie, or the whole show, becomes unwatched for the profile (the history stays) and leaves the row. Title pages offer *Rescan library* and *Refresh metadata* to those allowed. Library managers also have *Libraries* in the navigation.

**Player (2026-12-10).** The back link leads to the movie or show page and the heading names the title and episode. It has a speed menu, a picture-in-picture button and system media controls, and remembers volume and subtitle delay. *Account*, in the account menu, holds the personal details and sessions.

## Casting

Built (stage 1), only when an administrator has switched casting on:

- The player shows Google's Cast button above the picture; the framework hides it while there is no device or no support. If a television cannot reach this server, a line under the title says why instead. On a page that is not secure, it names the address to open.
- Choosing a device is what starts casting. The picture area then shows the poster or cover with "Playing on <device>", and the controls become the remote: timeline, play/pause, ±10 s, mute, volume, *Stop casting*, audio and subtitle menus. The keys and taps of the player act on the television.
- Connected, but the television does not play this file: a *Play on TV* button.
- At the end the next part or episode is offered as in the local player; moving on keeps casting.
- Stopping puts the local player at the television's position, paused.

Not built: a mini bar on every page while casting (only the player page loads Google's script, so a remote there is all there is; pressing the Cast button on any player page reaches it again), *Play on TV* on the title pages.

## Design preview

With `pms.uiPreview = true` (on in the Docker development stack, off by default) the pages under `/preview` show the components with invented sample data. They require sign-in and a profile like every other page, and are replaced by the real screens as those are built.

## Watch state

| State | Indicator |
|---|---|
| Unwatched | no mark (optional "new" dot when recently added) |
| Partially watched | progress bar and time left |
| Watched | check icon |

Show and season cards display the unwatched episode count. State is never conveyed by color alone.

## Player

- Controls: play/pause, ±10 s, timeline with time, volume, audio menu, subtitle menu (with delay), Cast button (where supported), fullscreen, next episode.
- Keyboard: Space/K play, ←/→ seek 10 s, ↑/↓ volume, F fullscreen, M mute, C subtitles, N next, Esc back.
- Touch: tap to show controls, double-tap sides to seek.
- Shows the playback mode on demand ("Direct Play", "Remux", …) with reasons.
- Next episode: countdown card near the end, cancellable; "still watching?" after three automatic episodes.
- Remote: `/remote`, in the account menu. On a phone, the account's open players (the most recent chosen by itself; a list when there are several): the title, a seek bar with the time, large *Back 10 s*, *Play/Pause* and *Forward 30 s* buttons, *Skip intro* or *Skip credits* while the player offers it, *Next episode* when there is one, and the audio and subtitle choices of the player. A player that has not answered for 6 seconds is greyed with *The player does not answer…*; after 15 seconds it is gone. Every web player of the account can be controlled; casting included, through the page that casts.
- Watch together: under the player, *Watch together* starts a party for the file at the current place and reloads the player in it. In a party a bar names the others watching (*Nobody else yet. Send the link.* when alone), with *Copy the invitation link* and *Leave*. Play, pause and moving are shared: whoever does it, everyone follows within about two seconds; the page does not start by itself but waits for the party. Anyone on the server who may play the file can join with the link; others get *not found*. Not while casting.
- Night mode: a moon button beside picture-in-picture evens out the sound for a low volume (quiet dialogue up, loud scenes down). Pressed, it stays on for the person on every device. Not shown while casting, or where the browser cannot route the sound (docs/STREAMING.md).
- Seek-bar pictures: hovering over the seek bar with a mouse or pen shows the frame at that place above the bar, with its time. Dragging with a finger or moving with the arrow keys (also a television remote in TV mode) shows it too, for a moment after the last step. Nothing shows for a file whose pictures are not made yet. Browser player only.
- Skip intro and Skip credits: a button low on the right of the picture while the position is inside the intro or the credits the worker found for the episode (docs/DATABASE.md, `media_markers`), until two seconds before their end; it seeks to the end. Browser player only; not while casting.
- While casting: see [Casting](#casting).
- Errors explain the cause and offer an action.
- Waiting: while a stream is prepared ("Preparing…", "Moving to the new position…", "Loading…") a spinner turns beside the text (`role="status"`); with `prefers-reduced-motion` it pulses slowly instead. While the first stream is prepared the picture of the title shows dimmed behind it: a movie's backdrop, else its poster; an episode's still, else its show's backdrop, else its show's poster. Without a picture only the spinner shows on the dark background. The picture goes when playback starts or fails, is decoration only (empty `alt`), comes from `/images/{id}` like every picture and never delays the stream.

Built (T6.4), reached with *Play* on the home, list and title pages and beside each readable file on a library page: play/pause, ±10 s, a timeline in the time of the file, volume (hidden below 576 px, where the device's buttons serve), mute, audio and subtitle menus, subtitle delay, fullscreen, the keys above, tap and double tap, and the playback mode with its reasons. The controls sit below the picture and lie over it only in fullscreen, where they step aside during playback. The picture leaves room on the first screen for the control bar (at most the window's height less 18rem). On a phone the time stands on its own line above one row of buttons, and ±10 s is the double tap on either side of the picture (its buttons are not shown below 576 px). The audio menu appears once the stream names its tracks; with one track it is that track's name as text, and the subtitle menu is not shown while the file has no subtitles (*Find subtitles* below is then the way to one). Until the stream gives its length the time reads "27:16 / –:––" rather than "/ 0:00". It resumes where the profile stopped (T6.5). When a file ends, a card over the picture offers the next part or episode: with autoplay it counts down 10 s and can be cancelled (also with Esc), and after three automatic starts it asks "Still watching?". N goes there at any moment. Not built: a next-episode button among the controls, the countdown before the end, a "start over" button. The Cast button appears when casting is on ([Casting](#casting)).

With video conversion on, picture subtitles can be chosen in the player and the Cast menu; they are marked *drawn into the picture*, and choosing or removing one restarts the stream at the same position (the delay adjustment does not apply to them). The C key does not turn one on unless it was chosen before. Without conversion they stay listed as unavailable. *Admin → Settings* has a *Video conversion* panel with a CPU warning, the largest picture size and the encoder (password required).

## Subtitles from the internet

- **Profile:** the profile form has *Subtitle language* (language names in the interface language; *No preference* is the default). It is the language the search uses.
- **Control:** *Find subtitles* in the player's menu area and under each present file on movie and episode pages. It opens a panel with the state ("Looking for subtitles…"), the results (release name, a badge for hearing impaired, *Use*), a *Try again* button after a failure, and the credit "Subtitles from SubDL."
- **Automatic:** when a movie page or the player opens, a profile that has a language and a file that has no subtitle in it gets the search without a click; the panel opens by itself only then. Episode lists and shows search on the button only. No profile language: the button says so and links to the profiles.
- **Result:** *Use* shows "Getting the subtitle…", then the player adds the subtitle to the subtitle menu and shows it at once; on a title page it says "The subtitle was added." and the player lists it.
- **Errors** say what is wrong in plain words: not set up (an administrator adds a key), key refused, limit reached, provider unreachable, unusable file. Results are text and escaped.

## Review queue (manual correction)

File name and parsed guess side by side with TMDB candidates; one click to accept; search with another title or year; edit season/episode; apply to all files of the same folder or show; ignore.

Built so far (T4.5), administrators only, linked from the account menu and from each title page: a list of titles to decide, a name search that finds any movie or show (matched or not, in any library) and a *Correct* button on every entry, and a list of files to look at or ignored; per title the stored candidates, a TMDB search, a record number, merging two titles, name and description, "no record" and "withdraw all corrections"; per file the movie or episodes it holds, ignore and recognize again. Candidates have no pictures (the browser never asks TMDB). Not built: parsed guess beside the candidates, and applying one correction to a whole folder.

## Responsive behavior

| Width | Layout |
|---|---|
| < 576 px | Bottom bar, 3-column compact grid or single-column list, filters in a sheet |
| 576–1199 px | 4–6 columns, collapsible filters |
| ≥ 1200 px | 6–10 columns, inline filters, extra list columns |

Every page with the navigation is as wide as the navigation (the layout's `.container`, owner's decision, 2026-12-21): no page centers a narrower column. A form panel keeps a readable width (40rem) and the phone remote a phone's (32rem), both at the start of the page, in line with the navigation.

## Accessibility and i18n

- WCAG 2.1 AA: contrast, visible focus, labels, keyboard operation, reduced motion.
- Dark theme default, light available.
- Keyboard focus is a discreet 1 px outline in the accent text color (65 %) on every control, replacing Bootstrap's shadows; a text field or select shows it by its accent border alone. TV mode keeps a 4 px outline, seen from the sofa. Form control borders keep enough contrast to be seen in both themes, and focused content stays clear of the bottom bar.
- The stand-alone error pages follow the system's light or dark preference, not the theme chosen in the app.
- English and Romanian, chosen in the account; before sign-in the browser's language decides.
- All strings in language files; CSS logical properties and Bootstrap's RTL build for right-to-left languages; locale-aware dates and numbers.
- Titles in mixed scripts render with `dir="auto"`.

## Future Google TV app

Keep information architecture shallow and every action reachable by directional navigation, so a later 10-foot client can mirror it through the API. No TV-specific web work in 1.0.

## Performance

Lazy-loaded fixed-size artwork, no layout shift, first useful view without waiting for JavaScript.
