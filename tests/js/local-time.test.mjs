// Unit tests of the viewer's own clock (public/assets/js/local-time.js).

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { formatTime } from '../../public/assets/js/local-time.js';

const AT = new Date('2026-12-24T22:50:00Z');

test('numeric times move to the viewer\'s zone, past midnight too', () => {
    assert.equal(formatTime(AT, 'numeric', 'en', 'Europe/Bucharest'), '2026-12-25 00:50');
    assert.equal(formatTime(AT, 'numeric', 'ro', 'UTC'), '2026-12-24 22:50');
});

test('a time alone', () => {
    assert.equal(formatTime(AT, 'time', 'en', 'Europe/Bucharest'), '00:50');
});

test('worded dates follow the language of the page', () => {
    assert.match(formatTime(AT, 'long', 'en', 'Europe/Bucharest'), /Dec 25, 2026.*00:50/);
    assert.match(formatTime(AT, 'short', 'ro', 'Europe/Bucharest'), /25 dec\..*00:50/);
});
