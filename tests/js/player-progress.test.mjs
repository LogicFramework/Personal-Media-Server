// Unit tests of the player's reporting (docs/API.md, Progress reports). Run
// with Node's own test runner, without packages: node --test tests/js/*.test.mjs

import assert from 'node:assert/strict';
import { test } from 'node:test';

import { ProgressReporter, progressUrl } from '../../public/assets/js/player/progress.js';

const FILE = '/stream/pmsg_a/file';
const HLS = '/stream/pmsg_b/hls/index.m3u8';

/** A server that answers when the test says so. */
function server() {
    const sent = [];
    const request = (url, options) => new Promise((resolve, reject) => {
        sent.push({ url, options, body: JSON.parse(options.body), answer: (ok = true) => resolve({ ok }), fail: reject });
    });

    return { sent, request };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

test('the report address is beside the media of the same grant', () => {
    assert.equal(progressUrl(FILE), '/stream/pmsg_a/progress');
    assert.equal(progressUrl(HLS), '/stream/pmsg_b/progress');
});

test('a report carries a whole position, no cookie, and survives leaving', () => {
    const { sent, request } = server();
    new ProgressReporter(request).report(FILE, 1234.6, 'playing');

    assert.equal(sent[0].url, '/stream/pmsg_a/progress');
    assert.deepEqual(sent[0].body, { position_ms: 1235, state: 'playing' });
    assert.equal(sent[0].options.method, 'POST');
    assert.equal(sent[0].options.credentials, 'omit');
    assert.equal(sent[0].options.keepalive, true);
});

test('reports go one at a time and a waiting one gives way to a newer one', async () => {
    const { sent, request } = server();
    const reporter = new ProgressReporter(request);
    reporter.report(FILE, 1000, 'playing');
    reporter.report(FILE, 2000, 'playing');
    reporter.report(FILE, 3000, 'paused');
    assert.equal(sent.length, 1);

    sent[0].answer();
    await settle();
    assert.deepEqual(sent.map((r) => r.body.position_ms), [1000, 3000]);
});

test('the end of the file is never replaced', async () => {
    const { sent, request } = server();
    const reporter = new ProgressReporter(request);
    reporter.report(FILE, 1000, 'playing');
    reporter.report(FILE, 9000, 'ended');
    reporter.report(FILE, 0, 'playing');
    sent[0].answer();
    await settle();
    sent[1].answer();
    await settle();

    assert.deepEqual(sent.map((r) => r.body.state), ['playing', 'ended', 'playing']);
});

test('a lost or refused report does not stop the following ones', async () => {
    const { sent, request } = server();
    const reporter = new ProgressReporter(request);
    reporter.report(FILE, 1000, 'playing');
    sent[0].fail(new TypeError('offline'));
    await settle();
    reporter.report(FILE, 2000, 'playing');
    sent[1].answer(false);
    await settle();
    reporter.report(FILE, 3000, 'playing');

    assert.equal(sent.length, 3);
});

test('the last report goes at once, ends the session and is the last of it', async () => {
    const { sent, request } = server();
    const reporter = new ProgressReporter(request);
    reporter.report(FILE, 1000, 'playing');
    reporter.report(FILE, 2000, 'playing');
    const released = reporter.release(FILE, 2500, 'paused');

    // Sent while the first is still on its way.
    assert.deepEqual(sent[1].body, { position_ms: 2500, state: 'paused', release: true });
    assert.equal(sent[1].options.keepalive, true);
    sent[0].answer();
    sent[1].answer();
    assert.equal(await released, true);

    reporter.report(FILE, 3000, 'playing');
    await settle();
    assert.equal(sent.length, 2);

    // Another session reports as before.
    reporter.report(HLS, 4000, 'playing');
    assert.equal(sent[2].url, '/stream/pmsg_b/progress');
});

test('a last report that does not get through is said to have failed', async () => {
    const { sent, request } = server();
    const reporter = new ProgressReporter(request);
    const refused = reporter.release(FILE, 1000, 'paused');
    sent[0].answer(false);
    assert.equal(await refused, false);

    const lost = reporter.release(HLS, 1000, 'paused');
    sent[1].fail(new TypeError('offline'));
    assert.equal(await lost, false);
});
