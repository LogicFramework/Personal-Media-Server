// Styled ASS/SSA subtitles (docs/STREAMING.md §7): when JASSUB is used, that it is
// loaded only then, and that its renderer ends when the subtitle changes or goes.

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { StyledRenderer, styledSupported, subtitleRenderer } from '../../public/assets/js/player/styled-subtitles.js';
import { Subtitles } from '../../public/assets/js/player/subtitles.js';
import { PlayerMemory } from '../../public/assets/js/player/memory.js';

const ASS = { id: 7, url: '/stream/t/subtitles/7.vtt', styled_url: '/stream/t/subtitles/7.ass', language: 'ja', format: 'ass' };
const SRT = { id: 8, url: '/stream/t/subtitles/8.vtt', styled_url: null, language: 'en', format: 'srt' };
const CAPABLE = { enabled: true, supported: true, casting: false, pictureInPicture: false };

test('ASS in a capable browser is drawn with its styles, everything else is text', () => {
    assert.equal(subtitleRenderer(ASS, CAPABLE), 'styled');
    assert.equal(subtitleRenderer(SRT, CAPABLE), 'text');
    assert.equal(subtitleRenderer(null, CAPABLE), null);
    // Cast receivers do not run JASSUB: the television gets WebVTT.
    assert.equal(subtitleRenderer(ASS, { ...CAPABLE, casting: true }), 'text');
    assert.equal(subtitleRenderer(ASS, { ...CAPABLE, supported: false }), 'text');
    assert.equal(subtitleRenderer(ASS, { ...CAPABLE, enabled: false }), 'text');
    // The picture-in-picture window shows the video without the canvas.
    assert.equal(subtitleRenderer(ASS, { ...CAPABLE, pictureInPicture: true }), 'text');
});

test('the browser needs WebAssembly, workers, OffscreenCanvas and requestVideoFrameCallback', () => {
    const fn = function () {};
    const capable = {
        WebAssembly: { instantiate: fn },
        Worker: fn,
        OffscreenCanvas: fn,
        ResizeObserver: fn,
        HTMLCanvasElement: { prototype: { transferControlToOffscreen: fn } },
        HTMLVideoElement: { prototype: { requestVideoFrameCallback: fn } },
    };

    assert.equal(styledSupported(capable), true);
    // Its polyfill (GPL-3.0) is not shipped.
    assert.equal(styledSupported({ ...capable, HTMLVideoElement: { prototype: {} } }), false);
    assert.equal(styledSupported({ ...capable, WebAssembly: undefined }), false);
    assert.equal(styledSupported({ ...capable, OffscreenCanvas: undefined }), false);
    assert.equal(styledSupported({ ...capable, Worker: undefined }), false);
    assert.equal(styledSupported({}), false);
});

/** A stand-in for the JASSUB class that records what happens to it. */
function fakeJassub({ fails = false } = {}) {
    const made = [];

    class Jassub {
        destroyed = false;
        resized = 0;

        constructor(options) {
            this.options = options;
            this.timeOffset = options.timeOffset;
            this.ready = fails ? Promise.reject(new Error('no WebAssembly')) : Promise.resolve();
            this.ready.catch(() => {});
            made.push(this);
        }

        async resize() {
            this.resized++;
        }

        async destroy() {
            this.destroyed = true;
        }
    }

    let loads = 0;
    const load = async () => {
        loads++;
        return Jassub;
    };

    return { made, load, loads: () => loads };
}

test('JASSUB is loaded only when a styled subtitle is started, with font queries off', async () => {
    const jassub = fakeJassub();
    const video = {};
    const renderer = new StyledRenderer(video, jassub.load);

    assert.equal(jassub.loads(), 0);
    assert.equal(renderer.active, false);

    assert.equal(await renderer.start('[Script Info]', -2), true);

    assert.equal(jassub.loads(), 1);
    assert.equal(renderer.active, true);
    const [instance] = jassub.made;
    assert.equal(instance.options.video, video);
    assert.equal(instance.options.subContent, '[Script Info]');
    assert.equal(instance.options.timeOffset, -2);
    // No Local Font Access prompt and no Google Fonts.
    assert.equal(instance.options.queryFonts, false);

    renderer.offset = -2.5;
    assert.equal(instance.timeOffset, -2.5);
    assert.equal(instance.resized, 1, 'drawn again, also while paused');

    renderer.destroy();
    assert.equal(instance.destroyed, true);
    assert.equal(renderer.active, false);
});

test('a second start ends the first renderer and its worker', async () => {
    const jassub = fakeJassub();
    const renderer = new StyledRenderer({}, jassub.load);

    const first = renderer.start('one', 0);
    const second = renderer.start('two', 0);

    assert.equal(await first, false);
    assert.equal(await second, true);
    assert.equal(jassub.made.length, 1, 'the replaced start made nothing');
    assert.equal(jassub.made[0].options.subContent, 'two');
});

test('a renderer that cannot run is cleaned up and rejects', async () => {
    const jassub = fakeJassub({ fails: true });
    const renderer = new StyledRenderer({}, jassub.load);

    await assert.rejects(renderer.start('x', 0), /no WebAssembly/);

    assert.equal(jassub.made[0].destroyed, true);
    assert.equal(renderer.active, false);
});

// ---- Subtitles: which path a subtitle takes ----

function page(responses) {
    const requested = [];
    const tracks = [];
    globalThis.fetch = async (url) => {
        requested.push(url);
        return new Response(responses[url] ?? '', { status: url in responses ? 200 : 404 });
    };
    globalThis.document = {
        createElement: () => {
            const element = {
                track: { mode: 'disabled', cues: [] },
                addEventListener() {},
                remove() {
                    tracks.splice(tracks.indexOf(element), 1);
                },
            };

            return element;
        },
    };
    const video = { append: (element) => tracks.push(element) };

    return { video, requested, tracks };
}

function states() {
    const seen = [];

    return { seen, report: (state) => seen.push(state) };
}

const RESPONSES = {
    [ASS.url]: 'WEBVTT\n\n00:01.000 --> 00:02.000\nplain\n',
    [ASS.styled_url]: '[Script Info]\nScriptType: v4.00+\n',
    [SRT.url]: 'WEBVTT\n\n00:01.000 --> 00:02.000\nhello\n',
};

test('an ASS subtitle in a capable browser goes to JASSUB, in file time with the delay', async () => {
    const { video, requested, tracks } = page(RESPONSES);
    const jassub = fakeJassub();
    const subtitles = new Subtitles(video, { styled: new StyledRenderer(video, jassub.load), context: () => CAPABLE });
    subtitles.delayMs = 500;
    const { seen, report } = states();

    await subtitles.show(ASS, 1.5, report);

    assert.deepEqual(requested, [ASS.styled_url]);
    assert.equal(tracks.length, 0, 'no text track as well');
    assert.equal(subtitles.styled, true);
    assert.deepEqual(seen, ['preparing', 'shown']);
    assert.equal(jassub.made[0].options.subContent, RESPONSES[ASS.styled_url]);
    // Element time 1.5 s + 0.5 s ahead of file time.
    assert.equal(jassub.made[0].options.timeOffset, -2);

    subtitles.delayBy(250);
    assert.equal(jassub.made[0].timeOffset, -2.25);
});

test('switching to another subtitle or turning them off ends JASSUB', async () => {
    const { video, tracks } = page(RESPONSES);
    const jassub = fakeJassub();
    const subtitles = new Subtitles(video, { styled: new StyledRenderer(video, jassub.load), context: () => CAPABLE });
    const { report } = states();

    await subtitles.show(ASS, 0, report);
    await subtitles.show(SRT, 0, report);

    assert.equal(jassub.made[0].destroyed, true);
    assert.equal(subtitles.styled, false);
    assert.equal(tracks.length, 1, 'the SubRip subtitle is a text track');

    await subtitles.show(ASS, 0, report);
    assert.equal(jassub.made.length, 2);
    assert.equal(tracks.length, 0);
    // Fetched once: the text is kept for the page.
    assert.equal(jassub.made[1].options.subContent, RESPONSES[ASS.styled_url]);

    await subtitles.show(null, 0, report);
    assert.equal(jassub.made[1].destroyed, true);

    await subtitles.show(ASS, 0, report);
    subtitles.clear();
    assert.equal(jassub.made[2].destroyed, true);
});

test('without the capability, while casting or with styles off, JASSUB is never loaded', async () => {
    for (const context of [
        { ...CAPABLE, supported: false },
        { ...CAPABLE, casting: true },
        { ...CAPABLE, enabled: false },
    ]) {
        const { video, requested, tracks } = page(RESPONSES);
        const jassub = fakeJassub();
        const subtitles = new Subtitles(video, { styled: new StyledRenderer(video, jassub.load), context: () => context });

        await subtitles.show(ASS, 0, states().report);

        assert.equal(jassub.loads(), 0, JSON.stringify(context));
        assert.deepEqual(requested, [ASS.url]);
        assert.equal(tracks.length, 1);
    }

    // A browser that cannot gets no renderer at all.
    const { video, tracks } = page(RESPONSES);
    await new Subtitles(video).show(ASS, 0, states().report);
    assert.equal(tracks.length, 1);
});

test('when JASSUB fails the WebVTT track stands in', async () => {
    const { video, requested, tracks } = page(RESPONSES);
    const jassub = fakeJassub({ fails: true });
    const subtitles = new Subtitles(video, { styled: new StyledRenderer(video, jassub.load), context: () => CAPABLE });
    const { seen, report } = states();
    const warn = console.warn;
    console.warn = () => {};

    try {
        await subtitles.show(ASS, 0, report);
    } finally {
        console.warn = warn;
    }

    assert.deepEqual(requested, [ASS.styled_url, ASS.url]);
    assert.equal(tracks.length, 1);
    assert.equal(subtitles.styled, false);
    assert.equal(seen.at(-1), 'shown');
});

test('picture-in-picture shows the same subtitle as text, and styled again after', async () => {
    const { video, tracks } = page(RESPONSES);
    const jassub = fakeJassub();
    let pictureInPicture = false;
    const subtitles = new Subtitles(video, {
        styled: new StyledRenderer(video, jassub.load),
        context: () => ({ ...CAPABLE, pictureInPicture }),
    });

    await subtitles.show(ASS, 0, states().report);
    pictureInPicture = true;
    await subtitles.refresh();
    await new Promise((resolve) => setTimeout(resolve, 0));

    assert.equal(jassub.made[0].destroyed, true);
    assert.equal(tracks.length, 1);

    pictureInPicture = false;
    subtitles.refresh();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(tracks.length, 0);
    assert.equal(subtitles.styled, true);
});

test('styled subtitles are on until turned off in this browser', () => {
    const items = new Map();
    const storage = { getItem: (key) => items.get(key) ?? null, setItem: (key, value) => items.set(key, value) };

    assert.equal(new PlayerMemory(storage).styledSubtitles(), true);
    new PlayerMemory(storage).saveStyledSubtitles(false);
    assert.equal(new PlayerMemory(storage).styledSubtitles(), false);
    new PlayerMemory(storage).saveStyledSubtitles(true);
    assert.equal(new PlayerMemory(storage).styledSubtitles(), true);
    assert.equal(new PlayerMemory(null).styledSubtitles(), true);
});
