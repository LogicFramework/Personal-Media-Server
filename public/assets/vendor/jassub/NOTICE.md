# JASSUB in this repository

The web player renders ASS/SSA subtitles with their styles through JASSUB, a
JavaScript wrapper around libass compiled to WebAssembly (docs/STREAMING.md §7).
The player loads it only when a styled subtitle is shown; no other page loads it.

## What is here

Taken from the npm registry tarballs listed below. Only the files needed at run
time are kept, in the upstream directory shape (`dist/…`); source maps,
TypeScript sources and declarations, tests and `package.json` files are left out.

| Package | Version | License | Files here | Source |
|---|---|---|---|---|
| `jassub` | 2.5.38 | wrapper: MIT (`LICENSE`); the package as a whole, with the compiled WebAssembly: `LGPL-2.1-or-later AND (FTL OR GPL-2.0-or-later) AND MIT AND MIT-Modern-Variant AND ISC AND NTP AND Zlib AND BSL-1.0` | `LICENSE`, `README.md`, `dist/jassub.js`, `dist/debug.js`, `dist/default.woff2`, `dist/wasm/jassub-worker{,-modern}.{js,wasm}`, `dist/worker/{worker,util,color-conversions}.js`, `dist/worker/renderers/{2d-renderer,canvas-base,webgl-base,webgl1-renderer,webgl2-renderer}.js` | https://www.npmjs.com/package/jassub, https://github.com/ThaUnknown/jassub |
| `abslink` | 1.3.1 | Apache-2.0 | `deps/abslink/{README.md,LICENSE,src/abslink.js,src/types.js,adapters/w3c.js}` | https://www.npmjs.com/package/abslink, https://github.com/ThaUnknown/abslink |
| `lfa-ponyfill` | 1.1.1 | MIT | `deps/lfa-ponyfill/{readme.md,LICENSE,index.js}` | https://www.npmjs.com/package/lfa-ponyfill, https://github.com/ThaUnknown/lfa-ponyfill |
| Liberation Sans (in `jassub`) | 2.00.5 | OFL-1.1 | `dist/default.woff2`, `OFL-1.1-default-font.txt` | shipped by `jassub` as its fallback font; https://github.com/liberationfonts/liberation-fonts |

- The WebAssembly binaries (`dist/wasm/*.wasm`) and their Emscripten loaders are
  unmodified. They contain libass and the libraries it is built with (FreeType,
  FriBidi, HarfBuzz and others); the license expression above is the one the
  package declares for that whole. Their sources and the build (`Dockerfile`,
  `Makefile`) are in the upstream repository at the matching version; the
  LGPL-2.1 parts can be rebuilt from there and the files replaced here.
- FreeType is used under the FreeType License (FTL): portions of this software
  are copyright © The FreeType Project (https://freetype.org). All rights
  reserved.
- `deps/abslink/LICENSE` is the standard Apache License 2.0 text: the package
  declares Apache-2.0 but ships no license file. `deps/lfa-ponyfill/LICENSE` is
  the standard MIT text with the author the package names, for the same reason.
- `OFL-1.1-default-font.txt` carries the copyright and license lines read from
  the font's own name table, followed by the SIL Open Font License 1.1.
- `lfa-ponyfill/fonts.json` (the Google Fonts list) is not shipped: the player
  turns font queries off (`queryFonts: false`), so JASSUB never asks the browser
  for local fonts (no Local Font Access permission prompt) and never reaches
  Google Fonts.
- The two `.wasm` builds are chosen at run time: the "modern" one needs relaxed
  SIMD and more than 2 GB of device memory, the other is the fallback.

## Modifications

Every byte is as published except:

1. Bare import specifiers are rewritten to relative paths, because there is no
   build step and import maps do not reliably apply inside module workers:
   - `dist/jassub.js`: `'abslink'` → `'../deps/abslink/src/abslink.js'`,
     `'abslink/w3c'` → `'../deps/abslink/adapters/w3c.js'`.
   - `dist/worker/worker.js`: `'abslink'` → `'../../deps/abslink/src/abslink.js'`,
     `'abslink/w3c'` → `'../../deps/abslink/adapters/w3c.js'`,
     `'lfa-ponyfill'` → `'../../deps/lfa-ponyfill/index.js'`.
   - `dist/debug.js`: `'throughput'` → `'../stubs/throughput.js'`.
   - `dist/worker/renderers/canvas-base.js`: `'../color-conversions'` →
     `'../color-conversions.js'` (published without its extension, which a
     browser cannot resolve).
2. `rvfc-polyfill` is not shipped: it is GPL-3.0. `dist/jassub.js` imports
   `'../stubs/video-frame-callback.js'` instead, an empty module of ours. JASSUB calls
   `HTMLVideoElement.requestVideoFrameCallback` directly, so the player offers
   styled subtitles only where the browser has it (Chrome and Edge 83+,
   Safari 15.4+, Firefox 132+) and shows the plain WebVTT track elsewhere.
3. `throughput` is not shipped: it is a CommonJS module that a browser cannot
   import. `stubs/throughput.js` (ours) returns 0 for every measurement; it only
   feeds JASSUB's debug statistics, which the player never turns on.

`tests/js/jassub-vendor.test.mjs` checks that every import is relative and resolves,
and that nothing under `dist/` or `deps/` refers to `rvfc-polyfill`.

## Updating

Unpack the new tarballs, copy the same files, repeat the modifications above,
run `node --test tests/js/*.test.mjs` and update this file and the license table
in docs/ARCHITECTURE.md §5.
