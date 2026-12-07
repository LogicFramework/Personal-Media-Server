// Unit tests of what the player offers after a file (docs/UI-UX.md, Player).

import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    AUTOMATIC_LIMIT, AutomaticStarts, Countdown, episodeName, findNext, offerMode,
} from '../../public/assets/js/player/next.js';

const TITLE = { id: 8, name: 'Ash', season_number: 1, episode_number: 2, show: { name: 'Ember' } };

function api(body, ok = true) {
    const asked = [];

    return { asked, request: async (url) => { asked.push(url); return { ok, json: async () => body }; } };
}

test('the next episode is asked for with the file just played', async () => {
    const { asked, request } = api({ data: { title: TITLE, media_file_id: 12 }, autoplay: true });
    const offer = await findNext({ titleId: 7, fileId: 11, nextPartFileId: null }, request);

    assert.deepEqual(asked, ['/api/v1/titles/7/next?media_file_id=11']);
    assert.deepEqual(offer, { kind: 'episode', fileId: 12, title: TITLE, autoplay: true });
});

test('the next part of a title comes before the next episode', async () => {
    const { request } = api({ data: { title: TITLE, media_file_id: 12 }, autoplay: false });

    assert.deepEqual(
        await findNext({ titleId: 7, fileId: 11, nextPartFileId: 30 }, request),
        { kind: 'part', fileId: 30, title: null, autoplay: false },
    );
});

test('nothing is offered after the last one, for unlinked files or when asking fails', async () => {
    const file = { titleId: 7, fileId: 11, nextPartFileId: null };

    assert.equal(await findNext(file, api({ data: null, autoplay: true }).request), null);
    assert.equal(await findNext(file, api({}, false).request), null);
    assert.equal(await findNext(file, async () => { throw new TypeError('offline'); }), null);

    const unlinked = api({});
    assert.equal(await findNext({ ...file, titleId: null }, unlinked.request), null);
    assert.deepEqual(unlinked.asked, []);
});

test('an episode is named by show, number and name', () => {
    const strings = { episodeCode: 'S{season} E{episode}' };

    assert.equal(episodeName(TITLE, strings), 'Ember · S1 E2 · Ash');
    assert.equal(episodeName({ ...TITLE, name: '' }, strings), 'Ember · S1 E2');
});

test('autoplay follows the profile and asks after several starts in a row', () => {
    const items = new Map();
    const starts = new AutomaticStarts({
        getItem: (key) => items.get(key) ?? null,
        setItem: (key, value) => items.set(key, value),
        removeItem: (key) => items.delete(key),
    });

    assert.equal(offerMode({ autoplay: false }, 0), 'manual');

    for (let i = 0; i < AUTOMATIC_LIMIT; i++) {
        assert.equal(offerMode({ autoplay: true }, starts.count), 'countdown');
        starts.add();
    }

    assert.equal(offerMode({ autoplay: true }, starts.count), 'ask');
    starts.reset();
    assert.equal(offerMode({ autoplay: true }, starts.count), 'countdown');

    // Without storage the count stays at zero.
    assert.equal(new AutomaticStarts(null).count, 0);
});

test('the countdown ticks, ends once and can be cancelled', () => {
    let step = null;
    const countdown = new Countdown({ every: (fn) => { step = fn; return 1; }, stop: () => { step = null; } });
    const seen = [];
    countdown.start(3, (left) => seen.push(left), () => seen.push('done'));

    while (step) {
        step();
    }

    assert.deepEqual(seen, [3, 2, 1, 'done']);

    countdown.start(3, () => {}, () => assert.fail('cancelled'));
    countdown.stop();
    assert.equal(step, null);
});
