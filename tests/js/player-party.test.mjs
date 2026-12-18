// Unit tests of how a viewer in a watch party follows the others.

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { follow, others } from '../../public/assets/js/player/party.js';

test('a playing party is ahead by the time since it changed', () => {
    const party = { playing: true, position_ms: 60_000, changed_at_ms: 1_000_000 };

    assert.deepEqual(follow(party, { playing: true, positionMs: 70_000 }, 1_010_000), { seekMs: null, play: null });
    assert.deepEqual(follow(party, { playing: true, positionMs: 60_000 }, 1_010_000), { seekMs: 70_000, play: null });
});

test('a paused party stays where it was and the viewer pauses', () => {
    const party = { playing: false, position_ms: 60_000, changed_at_ms: 1_000_000 };

    assert.deepEqual(follow(party, { playing: true, positionMs: 61_000 }, 1_050_000), { seekMs: null, play: false });
    assert.deepEqual(follow(party, { playing: false, positionMs: 0 }, 1_050_000), { seekMs: 60_000, play: null });
});

test('a viewer joins a playing party: moved and started', () => {
    const party = { playing: true, position_ms: 0, changed_at_ms: 1_000_000 };

    assert.deepEqual(follow(party, { playing: false, positionMs: 0 }, 1_300_000), { seekMs: 300_000, play: true });
});

test('the other members are named, not the viewer', () => {
    assert.equal(others([{ name: 'Ana', you: false }, { name: 'Me', you: true }, { name: 'Bob', you: false }]), 'Ana, Bob');
    assert.equal(others([{ name: 'Me', you: true }]), '');
});
