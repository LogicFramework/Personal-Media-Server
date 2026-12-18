import { test } from 'node:test';
import assert from 'node:assert/strict';
import { pointerFraction, previewLeft, thumbnailAt } from '../../public/assets/js/player/thumbnails.js';

const sheets = {
    urls: ['/s/a/thumbnails/sheet-001.jpg', '/s/a/thumbnails/sheet-002.jpg'],
    interval_ms: 10_000, width: 160, height: 90, columns: 10, rows: 10, count: 150,
};

test('the first frame is at the corner of the first sheet', () => {
    assert.deepEqual(thumbnailAt(sheets, 0), {
        url: '/s/a/thumbnails/sheet-001.jpg', x: 0, y: 0, width: 160, height: 90, sheetWidth: 1600, sheetHeight: 900,
    });
});

test('a frame is read left to right, then top to bottom', () => {
    const frame = thumbnailAt(sheets, 135_000); // frame 13

    assert.equal(frame.x, 3 * 160);
    assert.equal(frame.y, 1 * 90);
});

test('frames past the first hundred are on the next sheet', () => {
    const frame = thumbnailAt(sheets, 1_000_000 + 9_999); // frame 100

    assert.equal(frame.url, '/s/a/thumbnails/sheet-002.jpg');
    assert.deepEqual([frame.x, frame.y], [0, 0]);
});

test('a place past the end shows the last real frame, not the black filling', () => {
    const frame = thumbnailAt(sheets, 99_999_999);

    assert.equal(frame.url, '/s/a/thumbnails/sheet-002.jpg');
    assert.deepEqual([frame.x, frame.y], [9 * 160, 4 * 90]); // frame 149
    assert.deepEqual(thumbnailAt(sheets, -5_000), thumbnailAt(sheets, 0));
});

test('no frames, or broken ones, show nothing', () => {
    assert.equal(thumbnailAt(null, 1000), null);
    assert.equal(thumbnailAt(undefined, 1000), null);
    assert.equal(thumbnailAt({ ...sheets, urls: [] }, 1000), null);
    assert.equal(thumbnailAt({ ...sheets, interval_ms: 0 }, 1000), null);
    assert.equal(thumbnailAt(sheets, Number.NaN), null);
    // A count that says more than the sheets hold.
    assert.equal(thumbnailAt({ ...sheets, count: 500 }, 4_000_000), null);
});

test('the pointer gives a place along the bar, kept inside it', () => {
    const rect = { left: 100, width: 400 };

    assert.equal(pointerFraction(300, rect), 0.5);
    assert.equal(pointerFraction(50, rect), 0);
    assert.equal(pointerFraction(900, rect), 1);
    assert.equal(pointerFraction(200, rect, true), 0.75);
    assert.equal(pointerFraction(200, { left: 0, width: 0 }), 0);
});

test('the preview is centred on the place and stays over the bar', () => {
    assert.equal(previewLeft(0.5, 1000, 160), 420);
    assert.equal(previewLeft(0, 1000, 160), 0);
    assert.equal(previewLeft(1, 1000, 160), 840);
    // A bar narrower than the preview.
    assert.equal(previewLeft(0.5, 100, 160), 0);
});
