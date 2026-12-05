# UI / UX

## Principles

- A fast tool for a library you already own, not a discovery feed: no hero banners, autoplaying previews, recommendation rows or endless horizontal carousels.
- Compact and information-dense, with comfortable touch targets.
- Resume playback in one click; start any known title in three or fewer.
- Predictable: filters, sort and view are reflected in the URL and survive back navigation.
- Bootstrap 5.3 with a small theme layer; vanilla JavaScript modules; no build step.

## Navigation

Desktop: top bar — Home · Movies · TV Shows · My List · search field · profile menu (switch profile, preferences, Admin, sign out).
Mobile: bottom bar — Home · Movies · Shows · Search · My List.

```
Sign in → Profile picker (PIN) → Home
Home → title → player
Movies / Shows → filter / sort → title → player
Show → season → episode → player
```

## Screens

| Screen | Content |
|---|---|
| Sign in | Username, password. No catalog information. |
| Profile picker | Avatars; PIN pad when protected; remembers the profile per device if it has no PIN. |
| Home | *Continue watching* (compact, resume on click), *Next up*, *Recently added* as a short list. |
| Movies / Shows | Toolbar (search, sort, filters, grid/list toggle, count) and results with numbered pagination. |
| List view | Dense rows: small poster, title, year, duration, resolution, watch state, quick play. |
| Grid view | Posters with title, year, state badge and progress bar. |
| Movie detail | Poster, facts, overview, play/resume, watched, favorite, watchlist, version/audio/subtitle choice, cast, subdued backdrop. |
| Show detail | Header, season selector, episode list with state and progress, *Play next*. |
| Search | Results as you type (debounced), grouped by Movies, Shows, Episodes, People. |
| My List | Tabs: Watchlist, Favorites, History. |
| Player | See below. |
| Admin | Libraries, Review queue, Jobs and scans, Streams, Users, Settings, Health. |
| About | Version, licenses, TMDB logo and notice. |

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
- While casting: remote-control view with the same track menus; a persistent mini controller on other pages.
- Errors explain the cause and offer an action.

## Review queue (manual correction)

File name and parsed guess side by side with TMDB candidates; one click to accept; search with another title or year; edit season/episode; apply to all files of the same folder or show; ignore.

## External sources (optional module, not implemented)

Nothing appears while the module is disabled.

| Screen | Content |
|---|---|
| Following (profile) | Followed shows: next unwatched, new, upcoming, missing; compact list, no recommendations |
| Show detail | *Follow* action and episode status badges (upcoming, new, missing, available) beside watch state |
| Admin → Sources | List with method used, health, last and next scan; add source with terms confirmation and AI switch |
| Admin → Rules | Candidate preview of extracted items, validation report, approve, reject, version history, rollback |
| Admin → AI | Providers, write-only keys, limits, usage and estimated cost |
| Admin → Downloads | Authorization per source, queue, items awaiting approval |

## Responsive behavior

| Width | Layout |
|---|---|
| < 576 px | Bottom bar, 3-column compact grid or single-column list, filters in a sheet |
| 576–1199 px | 4–6 columns, collapsible filters |
| ≥ 1200 px | 6–10 columns, inline filters, extra list columns |

## Accessibility and i18n

- WCAG 2.1 AA: contrast, visible focus, labels, keyboard operation, reduced motion.
- Dark theme default, light available.
- All strings in language files; CSS logical properties and Bootstrap's RTL build for right-to-left languages; locale-aware dates and numbers.
- Titles in mixed scripts render with `dir="auto"`.

## Future Google TV app

Keep information architecture shallow and every action reachable by directional navigation, so a later 10-foot client can mirror it through the API. No TV-specific web work in 1.0.

## Performance

Lazy-loaded fixed-size artwork, no layout shift, first useful view without waiting for JavaScript.
