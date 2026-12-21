// The header bell's count and the bodies it sends. Run: node --test tests/js

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { badgeText, readBody } from '../../public/assets/js/notifications.js';

test('the count is hidden at zero and capped at 99+', () => {
    assert.equal(badgeText(0), '');
    assert.equal(badgeText(-3), '');
    assert.equal(badgeText(Number.NaN), '');
    assert.equal(badgeText(7), '7');
    assert.equal(badgeText(99), '99');
    assert.equal(badgeText(100), '99+');
});

test('marking all sends only "all"', () => {
    assert.deepEqual(readBody(true, ['4', '5']), { all: true });
});

test('marking some sends their ids once, as numbers', () => {
    assert.deepEqual(readBody(false, ['12', '11', '12', 'x', '0', '-2']), { ids: [12, 11] });
});
