# Roadmap

Risk first: nothing large is built until playback and Cast are proven on the real hardware. Detailed checklist: [TASKS](TASKS.md). No dates yet; each phase ends with a review gate.

| Phase | Goal | Gate to leave the phase |
|---|---|---|
| 0 — Foundation | Documentation and decisions | Architecture, open questions and roadmap approved |
| 1 — Proof of concept | Prove Cast, subtitles, playback authorization and low-resource streaming | [STREAMING §10](docs/STREAMING.md#10-proof-of-concept--exit-criteria) results recorded; ADR-04 to ADR-08 confirmed or replaced; go/no-go |
| 2 — Core platform | Skeleton, CI, accounts, profiles, PIN, jobs, deployment dry run | Runs under Docker and aaPanel; security tests pass |
| 3 — Library | Folders, safe incremental scanning, probing, recognition | Real library scanned; originals untouched; safety tests pass |
| 4 — Metadata and correction | TMDB, artwork, review queue, manual matching, expiry | Library identified and correctable |
| 5 — Browsing | Home, lists and grid, details, search, filters, favorites, watchlist | Performance targets met |
| 6 — Playback | Production player, modes, tracks, subtitles, progress, next episode | **MVP**: daily use in the browser |
| 7 — Google Cast | Sender, receiver, tracks, progress | Reliable on the household Google TV |
| 8 — Hardening and 1.0 | Admin polish, health, backups, accessibility, i18n check, security review | Restore tested; 1.0 tagged |
| Later | Optional video transcoding, parental controls, second language, alternate audio renditions, native Google TV app | By demand |

## Dependencies and parallelism

- Phase 1 needs answers to Q-01 to Q-05 and access to the target server and Google TV.
- Phases 2 → 3 → 4 → 5 are sequential. Phase 7 follows 6.
- The PoC code is disposable. Only the decision engine tests, the Nginx rules and the findings are expected to carry over.

## If the proof of concept fails

| Failure | Fallback |
|---|---|
| Per-segment PHP authorization too costly | Cache grant lookups, or Nginx signed URLs with short lifetimes |
| Live HLS remux unreliable | Remux to a cached MP4, then Direct Play |
| No trusted certificate possible | Cast postponed; browser playback only |
| Custom receiver not justified | Default receiver with sender-reported progress; CST-04 dropped |
