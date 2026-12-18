import { test } from 'node:test';
import assert from 'node:assert/strict';
import { clock, estimatePosition, pick } from '../../public/assets/js/phone-remote.js';

test('a playing player moves on between answers, a paused one does not', () => {
    const playing = { playing: true, position_ms: 60_000, duration_ms: 600_000, seen_ms_ago: 1000 };

    assert.equal(estimatePosition(playing, 500), 61_500);
    assert.equal(estimatePosition({ ...playing, playing: false }, 500), 60_000);
    // Never past the end.
    assert.equal(estimatePosition({ ...playing, position_ms: 599_000 }, 9000), 600_000);
    assert.equal(estimatePosition({ ...playing, duration_ms: null }, 0), 61_000);
});

test('the chosen player stays chosen while it is there; one alone is chosen by itself', () => {
    const players = [{ id: 'a' }, { id: 'b' }];

    assert.equal(pick(players, 'b'), 'b');
    assert.equal(pick(players, null), null);
    assert.equal(pick([{ id: 'a' }], null), 'a');
    assert.equal(pick([{ id: 'a' }], 'gone'), 'a');
    assert.equal(pick([], 'a'), null);
});

test('times read like a clock', () => {
    assert.equal(clock(0), '0:00');
    assert.equal(clock(123_000), '2:03');
    assert.equal(clock(3_723_000), '1:02:03');
    assert.equal(clock(-5), '0:00');
});
