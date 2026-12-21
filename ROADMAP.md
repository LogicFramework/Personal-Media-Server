# Roadmap

Risk first: nothing large is built until playback and Cast are proven on the real hardware. Detailed checklist: [TASKS](TASKS.md). No dates yet; each phase ends with a review gate.

| Phase | Goal | Gate to leave the phase |
|---|---|---|
| 0 — Foundation | Documentation and decisions | Architecture, open questions and roadmap approved |
| 1 — Proof of concept | Prove Cast, subtitles, playback authorization and low-resource streaming | [STREAMING §10](docs/STREAMING.md#10-proof-of-concept--exit-criteria) results recorded; ADR-04 to ADR-08 confirmed or replaced; go/no-go |
| 2 — Core platform | Skeleton, CI, accounts, jobs, deployment dry run | Runs under Docker; security tests pass |
| 3 — Library | Folders, safe incremental scanning, probing, recognition | Real library scanned; originals untouched; safety tests pass |
| 4 — Metadata and correction | TMDB, artwork, review queue, manual matching, expiry | Library identified and correctable |
| 5 — Browsing | Home, lists and grid, details, search, filters, history | Performance targets met |
| 6 — Playback | Production player, modes, tracks, subtitles, progress, next episode | **MVP**: daily use in the browser |
| 7 — Google Cast | Sender, receiver, tracks, progress | Reliable on the household Google TV |
| 8 — Hardening and 1.0 | Admin polish, health, backups, accessibility, i18n check, security review | Restore tested; 1.0 tagged |
| 15 — Likes and discovery | Likes and dislikes; suggestions of titles the server does not have; wanted list (asked by the owner on 2026-12-21; [design](docs/superpowers/specs/2026-12-21-ratings-and-discovery-design.md)) | The weights tuned on the owner's library; the pages checked in a browser |
| Later | Parental controls, more interface languages, alternate audio renditions, custom Cast receiver, native Google TV app | By demand |

## Phase 9

The external sources module was built in Phase 9 and **removed on 2026-12-09 at the owner's decision** (code, tables, documents and requirements EXT-01 to EXT-13). It is in the git history if it is wanted again.

## Building ahead of the gates

On 2026-12-04 the owner asked to build, in parallel, anything that does not depend on unbuilt work and can be tested. Such components may be built before their phase; a phase is complete only when its gate passes.

## Dependencies and parallelism

- Phase 1 needs answers to Q-01 to Q-05 and access to the target server and Google TV.
- Phases 2 → 3 → 4 → 5 are completed in sequence. Phase 7 follows 6.
- The PoC code is disposable. Only the decision engine tests, the Nginx rules and the findings are expected to carry over.

## If the proof of concept fails

| Failure | Fallback |
|---|---|
| Per-segment PHP authorization too costly | Cache grant lookups, or Nginx signed URLs with short lifetimes |
| Live HLS remux unreliable | Remux to a cached MP4, then Direct Play |
| No trusted certificate possible | Cast postponed; browser playback only |
| Custom receiver not justified | Default receiver with sender-reported progress; CST-04 dropped |
