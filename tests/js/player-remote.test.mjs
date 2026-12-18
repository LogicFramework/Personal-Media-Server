import { test } from 'node:test';
import assert from 'node:assert/strict';
import { planCommand } from '../../public/assets/js/player/remote.js';

const state = {
    playing: true,
    position_ms: 60_000,
    duration_ms: 600_000,
    marker: null,
    has_next: false,
    audio: [{ index: 1, selected: true }, { index: 2, selected: false }],
    subtitles: [{ id: 7, selected: false }, { id: 8, selected: false }],
};

test('play and pause only when they change something', () => {
    assert.equal(planCommand({ command: 'play' }, state), null);
    assert.deepEqual(planCommand({ command: 'pause' }, state), { type: 'pause' });
    assert.deepEqual(planCommand({ command: 'play' }, { ...state, playing: false }), { type: 'play' });
    assert.equal(planCommand({ command: 'pause' }, { ...state, playing: false }), null);
});

test('moving stays inside the file', () => {
    assert.deepEqual(planCommand({ command: 'skip', value: 30 }, state), { type: 'seek', ms: 90_000 });
    assert.deepEqual(planCommand({ command: 'skip', value: -600 }, state), { type: 'seek', ms: 0 });
    assert.deepEqual(planCommand({ command: 'skip', value: 3600 }, state), { type: 'seek', ms: 600_000 });
    assert.deepEqual(planCommand({ command: 'seek', value: 123_456 }, state), { type: 'seek', ms: 123_456 });
    assert.deepEqual(planCommand({ command: 'seek', value: 9_999_999 }, state), { type: 'seek', ms: 600_000 });
    // A file whose length is not known yet is not cut short.
    assert.deepEqual(planCommand({ command: 'skip', value: 30 }, { ...state, duration_ms: null }), { type: 'seek', ms: 90_000 });
    assert.equal(planCommand({ command: 'seek', value: null }, state), null);
});

test('skipping the intro and the next episode only when there is one', () => {
    assert.equal(planCommand({ command: 'skip_marker' }, state), null);
    assert.deepEqual(planCommand({ command: 'skip_marker' }, { ...state, marker: 'intro' }), { type: 'skipMarker' });
    assert.equal(planCommand({ command: 'next' }, state), null);
    assert.deepEqual(planCommand({ command: 'next' }, { ...state, has_next: true }), { type: 'next' });
});

test('a track is chosen only when it exists and is not chosen already', () => {
    assert.deepEqual(planCommand({ command: 'audio', value: 2 }, state), { type: 'audio', index: 2 });
    assert.equal(planCommand({ command: 'audio', value: 1 }, state), null);
    assert.equal(planCommand({ command: 'audio', value: 9 }, state), null);
    assert.deepEqual(planCommand({ command: 'subtitle', value: 8 }, state), { type: 'subtitle', id: 8 });
    assert.equal(planCommand({ command: 'subtitle', value: 99 }, state), null);
    // 0 is off: nothing to do while none is on, then it turns the chosen one off.
    assert.equal(planCommand({ command: 'subtitle', value: 0 }, state), null);
    const on = { ...state, subtitles: [{ id: 7, selected: true }, { id: 8, selected: false }] };
    assert.deepEqual(planCommand({ command: 'subtitle', value: 0 }, on), { type: 'subtitle', id: null });
    assert.equal(planCommand({ command: 'subtitle', value: 7 }, on), null);
});

test('an unknown command does nothing', () => {
    assert.equal(planCommand({ command: 'format_disk' }, state), null);
});
