// Unit tests of when the player offers to skip the intro or the credits.

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { activeMarker } from '../../public/assets/js/player/markers.js';

const markers = { intro: { start_ms: 60_000, end_ms: 100_000 }, credits: { start_ms: 3_000_000, end_ms: 3_060_000 } };

test('inside the intro the end of the intro is offered', () => {
    assert.deepEqual(activeMarker(markers, 60_000), { kind: 'intro', endMs: 100_000 });
    assert.deepEqual(activeMarker(markers, 90_000), { kind: 'intro', endMs: 100_000 });
});

test('before, after and in the last two seconds nothing is offered', () => {
    assert.equal(activeMarker(markers, 59_999), null);
    assert.equal(activeMarker(markers, 98_500), null);
    assert.equal(activeMarker(markers, 200_000), null);
});

test('the credits are offered too, and nothing without markers', () => {
    assert.deepEqual(activeMarker(markers, 3_010_000), { kind: 'credits', endMs: 3_060_000 });
    assert.equal(activeMarker(undefined, 70_000), null);
    assert.equal(activeMarker({ intro: null, credits: null }, 70_000), null);
});
