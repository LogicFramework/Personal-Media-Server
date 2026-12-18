import { test } from 'node:test';
import assert from 'node:assert/strict';
import { nightSettings, nightSupported } from '../../public/assets/js/player/night.js';

test('the compressor lifts quiet parts and holds loud ones', () => {
    const { compressor, gain, limiter } = nightSettings();

    assert.equal(compressor.threshold, -30);
    assert.equal(compressor.ratio, 6);
    assert.ok(compressor.attack <= 0.01, 'quick enough for a gunshot');
    assert.ok(compressor.release >= 0.1 && compressor.release <= 0.5, 'no pumping between words');
    // Half of the 25 dB a full-scale signal loses comes back: 12.5 dB, about 4.2 times.
    assert.equal(gain, 4.217);
    // Every value is within what a DynamicsCompressorNode accepts.
    for (const values of [compressor, limiter]) {
        assert.ok(values.threshold >= -100 && values.threshold <= 0);
        assert.ok(values.knee >= 0 && values.knee <= 40);
        assert.ok(values.ratio >= 1 && values.ratio <= 20);
        assert.ok(values.attack >= 0 && values.attack <= 1);
        assert.ok(values.release >= 0 && values.release <= 1);
    }
});

test('the limiter keeps the made-up gain from clipping', () => {
    const { limiter } = nightSettings();

    assert.ok(limiter.threshold < 0);
    assert.ok(limiter.ratio >= 20);
    assert.ok(limiter.attack < nightSettings().compressor.attack);
});

test('offered where Web Audio hears the stream, never while casting', () => {
    const base = { audioContext: true, nativeHls: false, hls: false, casting: false };

    assert.equal(nightSupported(base), true);
    assert.equal(nightSupported({ ...base, hls: true }), true);
    // Safari playing HLS itself: Web Audio would hear silence.
    assert.equal(nightSupported({ ...base, hls: true, nativeHls: true }), false);
    // Safari playing a file directly is fine.
    assert.equal(nightSupported({ ...base, nativeHls: true }), true);
    assert.equal(nightSupported({ ...base, casting: true }), false);
    assert.equal(nightSupported({ ...base, audioContext: false }), false);
});
