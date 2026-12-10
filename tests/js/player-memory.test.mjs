// Unit tests of what the player remembers and what it tells the system's media
// controls (docs/UI-UX.md, Player).

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { initMediaSession } from '../../public/assets/js/player/media-session.js';
import { DELAYS_KEPT, PlayerMemory, trackId } from '../../public/assets/js/player/memory.js';

function storage(items = new Map()) {
    return { items, getItem: (key) => items.get(key) ?? null, setItem: (key, value) => items.set(key, value) };
}

test('the volume and the delay of a subtitle survive the page', () => {
    const kept = storage();
    const memory = new PlayerMemory(kept);
    assert.equal(memory.volume(), null);
    assert.equal(memory.delay(4), 0);

    memory.saveVolume(0.4, true);
    memory.saveDelay(4, -500);

    const again = new PlayerMemory(kept);
    assert.deepEqual(again.volume(), { volume: 0.4, muted: true });
    assert.equal(again.delay(4), -500);
    assert.equal(again.delay(5), 0);

    again.saveDelay(4, 0);
    assert.equal(new PlayerMemory(kept).delay(4), 0);
});

test('only the delays set last are kept', () => {
    const memory = new PlayerMemory(storage());

    for (let id = 1; id <= DELAYS_KEPT + 1; id++) {
        memory.saveDelay(id, 250);
    }

    assert.equal(memory.delay(1), 0);
    assert.equal(memory.delay(2), 250);
});

test('broken or refused storage leaves the page working', () => {
    const items = new Map([['pms_volume', '{'], ['pms_subtitle_delays', '{"a":1}']]);
    assert.equal(new PlayerMemory(storage(items)).volume(), null);
    assert.equal(new PlayerMemory(storage(new Map([['pms_volume', '{"volume":7}']]))).volume(), null);

    const refused = new PlayerMemory({ getItem: () => { throw new Error(); }, setItem: () => { throw new Error(); } });
    refused.saveVolume(1, false);
    refused.saveDelay(3, 250);
    assert.equal(refused.delay(3), 250);
    assert.equal(new PlayerMemory(null).volume(), null);
});

test('a preselected track is a number, zero included, or nothing', () => {
    assert.equal(trackId(''), null);
    assert.equal(trackId(undefined), null);
    assert.equal(trackId('0'), 0);
    assert.equal(trackId('12'), 12);
});

test('the media controls get the title and speak the time of the file', () => {
    const handlers = {};
    const states = [];
    const asked = [];
    const session = {
        setActionHandler: (name, handler) => {
            if (name === 'seekto') {
                throw new TypeError('unknown');
            }

            handlers[name] = handler;
        },
        setPositionState: (state) => states.push(state),
    };
    class Metadata {
        constructor(values) { Object.assign(this, values); }
    }

    const controls = initMediaSession({ title: 'Ember · S1 · E2', artwork: '/images/3' }, {
        play: () => asked.push('play'),
        pause: () => asked.push('pause'),
        skip: (seconds) => asked.push(seconds),
        seek: (ms) => asked.push(ms),
        previous: null,
        next: () => asked.push('next'),
    }, session, Metadata);

    assert.equal(session.metadata.title, 'Ember · S1 · E2');
    assert.deepEqual(session.metadata.artwork, [{ src: '/images/3' }]);
    assert.equal(handlers.previoustrack, null);

    handlers.seekbackward({});
    handlers.seekforward({ seekOffset: 30 });
    handlers.nexttrack();
    assert.deepEqual(asked, [-10, 30, 'next']);

    controls.update({ playing: true, positionMs: 700_000, durationMs: 600_000, rate: 1.5 });
    controls.update({ playing: false, positionMs: 0, durationMs: 0, rate: 1 });
    assert.deepEqual(states, [{ duration: 600, position: 600, playbackRate: 1.5 }]);
    assert.equal(session.playbackState, 'paused');

    // A browser without the API.
    initMediaSession({ title: 'x', artwork: null }, {}, undefined).update({});
});
