// Unit tests of the arrow-key navigation of TV mode: which control the focus moves to.

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { nearest } from '../../public/assets/js/tv.js';

const box = (left, top, width = 100, height = 150) => ({ left, top, width, height });

// A row of posters, a second row below it, and a button above the first.
const layout = {
    a1: box(0, 200), a2: box(120, 200), a3: box(240, 200),
    b1: box(0, 420), b2: box(120, 420),
    top: box(200, 0, 80, 40),
};
const all = (except) => Object.entries(layout).filter(([name]) => name !== except).map(([name, rect]) => ({ rect, item: name }));

test('right and left stay in the row', () => {
    assert.equal(nearest(layout.a1, all('a1'), 'right'), 'a2');
    assert.equal(nearest(layout.a2, all('a2'), 'right'), 'a3');
    assert.equal(nearest(layout.a2, all('a2'), 'left'), 'a1');
});

test('the end of a row goes nowhere rather than to another row', () => {
    assert.equal(nearest(layout.a3, all('a3'), 'right'), null);
    assert.equal(nearest(layout.b2, all('b2'), 'right'), null);
});

test('down goes to the poster below, not to a farther one beside it', () => {
    assert.equal(nearest(layout.a2, all('a2'), 'down'), 'b2');
    assert.equal(nearest(layout.a3, all('a3'), 'down'), 'b2');
});

test('up from the row reaches the button above it', () => {
    assert.equal(nearest(layout.a3, all('a3'), 'up'), 'top');
    assert.equal(nearest(layout.b1, all('b1'), 'up'), 'a1');
});

test('down goes to the next row even when it is short, never past it', () => {
    // A button on the right, a short row of two at the start below it, a full row under that.
    const rows = {
        resume: box(700, 0, 140, 50),
        c1: box(0, 120), c2: box(120, 120),
        e1: box(0, 340), e2: box(120, 340), e3: box(240, 340), e4: box(700, 340),
    };
    const others = (except) => Object.entries(rows).filter(([name]) => name !== except).map(([name, rect]) => ({ rect, item: name }));

    assert.equal(nearest(rows.resume, others('resume'), 'down'), 'c2');
    assert.equal(nearest(rows.e4, others('e4'), 'up'), 'c2');
    assert.equal(nearest(rows.c1, others('c1'), 'down'), 'e1');
});
