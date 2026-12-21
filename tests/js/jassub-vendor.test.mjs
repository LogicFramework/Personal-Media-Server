import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync, existsSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

// The vendored JASSUB runs without a build step: every import must be a path a
// browser can resolve, and the GPL-3.0 rvfc-polyfill must not come back
// (public/assets/vendor/jassub/NOTICE.md).

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../../public/assets/vendor/jassub');

// Reached only when JASSUB queries Google Fonts, which the player turns off.
const NEVER_LOADED = new Set(['deps/lfa-ponyfill/fonts.json']);

function files(directory) {
    return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
        const path = join(directory, entry.name);

        return entry.isDirectory() ? files(path) : [path];
    });
}

const scripts = files(ROOT).filter((path) => path.endsWith('.js'));

/** Static imports and re-exports, and dynamic imports of a string literal. */
function specifiers(source) {
    // Comments may quote imports that never run.
    const code = source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    const found = [];

    for (const pattern of [
        /^\s*import\s+['"]([^'"]+)['"]/gm,
        /^\s*(?:import|export)\s[^'";]*?\sfrom\s*['"]([^'"]+)['"]/gm,
        /\bimport\(\s*['"]([^'"]+)['"]/g,
    ]) {
        for (const match of code.matchAll(pattern)) {
            found.push(match[1]);
        }
    }

    return found;
}

test('the runtime files are there', () => {
    for (const name of [
        'dist/jassub.js',
        'dist/worker/worker.js',
        'dist/wasm/jassub-worker.js',
        'dist/wasm/jassub-worker.wasm',
        'dist/wasm/jassub-worker-modern.js',
        'dist/wasm/jassub-worker-modern.wasm',
        'dist/default.woff2',
        'LICENSE',
        'NOTICE.md',
        'OFL-1.1-default-font.txt',
        'deps/abslink/LICENSE',
        'deps/lfa-ponyfill/LICENSE',
    ]) {
        assert.ok(existsSync(join(ROOT, name)), name);
    }

    // Neither source maps nor TypeScript: only what a browser runs.
    assert.deepEqual(files(ROOT).filter((path) => /\.(map|ts)$/.test(path)), []);
});

test('every import is relative and resolves to a vendored file', () => {
    let checked = 0;

    for (const script of scripts) {
        for (const specifier of specifiers(readFileSync(script, 'utf8'))) {
            const name = relative(ROOT, script);
            assert.match(specifier, /^\.\.?\//, `bare specifier "${specifier}" in ${name}`);
            assert.match(specifier, /\.(js|json)$/, `"${specifier}" in ${name} has no extension`);
            const target = relative(ROOT, resolve(dirname(script), specifier)).replaceAll('\\', '/');

            if (!NEVER_LOADED.has(target)) {
                assert.ok(existsSync(resolve(dirname(script), specifier)), `"${specifier}" in ${name} is missing`);
                checked++;
            }
        }
    }

    assert.ok(checked >= 15, `only ${checked} imports were found`);
});

test('the GPL-3.0 rvfc-polyfill is not shipped', () => {
    for (const path of files(ROOT).filter((file) => /[\\/](dist|deps)[\\/]/.test(file) && /\.(js|json)$/.test(file))) {
        assert.ok(!readFileSync(path, 'utf8').includes('rvfc-polyfill'), relative(ROOT, path));
    }

    assert.ok(!existsSync(join(ROOT, 'node_modules')));
    assert.deepEqual(readFileSync(join(ROOT, 'stubs/video-frame-callback.js'), 'utf8').match(/^\s*(import|export)\b/m), null);
});

test('the specifier scanner sees what it must', () => {
    assert.deepEqual(
        specifiers("import 'a';\nimport { b } from \"b\";\nexport * from './c.js';\nconst d = await import('./d.js');\n// import 'e';"),
        ['a', 'b', './c.js', './d.js'],
    );
});
