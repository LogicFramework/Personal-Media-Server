// Unit tests of the Cast sender (docs/STREAMING.md §9) against a fake of
// Google's framework and of the playback API. No Cast device is involved.

import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    absoluteUrl, continueOnTv, describeSession, loadRequest, playlist, subtitleUrl, takeContinue,
} from '../../public/assets/js/player/cast-media.js';
import { CastController } from '../../public/assets/js/player/cast.js';

const BASE = 'https://pms.example.com/';

function session(over = {}) {
    return {
        id: 'sid-1',
        mode: 'direct',
        url: '/stream/pmsg_a/file',
        content_type: 'video/mp4',
        duration_ms: 600_000,
        audio_tracks: [
            { index: 1, codec: 'aac', channels: 2, language: 'en', label: null, selected: true },
            { index: 2, codec: 'aac', channels: 2, language: 'ro', label: null, selected: false },
        ],
        subtitles: [
            { id: 5, url: '/stream/pmsg_a/subtitles/5.vtt', language: 'ro', forced: false, sdh: false, format: 'srt' },
            { id: 6, url: null, language: 'en', forced: false, sdh: false, format: 'hdmv_pgs_subtitle' },
        ],
        cast: { base_url: BASE, title: 'Ember', subtitle: 'S1 · E2', image_url: `${BASE}stream/pmsg_a/poster` },
        ...over,
    };
}

/** The parts of chrome.cast that the sender uses. */
function fakeChromeCast() {
    class Named {
        constructor(...args) {
            this.args = args;
        }
    }

    class MediaInfo {
        constructor(contentId, contentType) {
            Object.assign(this, { contentId, contentType });
        }
    }

    class Track {
        constructor(trackId, type) {
            Object.assign(this, { trackId, type });
        }
    }

    class LoadRequest {
        constructor(media) {
            this.media = media;
        }
    }

    class EditTracksInfoRequest {
        constructor(activeTrackIds) {
            this.activeTrackIds = activeTrackIds;
        }
    }

    return {
        AutoJoinPolicy: { ORIGIN_SCOPED: 'origin_scoped' },
        Image: class {
            constructor(url) {
                this.url = url;
            }
        },
        media: {
            DEFAULT_MEDIA_RECEIVER_APP_ID: 'CC1AD845',
            MediaInfo,
            Track,
            LoadRequest,
            EditTracksInfoRequest,
            GenericMediaMetadata: Named,
            StreamType: { BUFFERED: 'BUFFERED' },
            TrackType: { TEXT: 'TEXT' },
            TextTrackType: { SUBTITLES: 'SUBTITLES' },
            HlsSegmentFormat: { FMP4: 'fmp4' },
            HlsVideoSegmentFormat: { FMP4: 'fmp4' },
            PlayerState: { IDLE: 'IDLE', PLAYING: 'PLAYING', PAUSED: 'PAUSED' },
            IdleReason: { FINISHED: 'FINISHED', ERROR: 'ERROR', CANCELLED: 'CANCELLED' },
        },
    };
}

/** cast.framework with one television. */
function fakeFramework() {
    const tv = { session: null, listeners: {}, player: null, calls: [], loads: [], edits: [], options: null };

    const mediaSession = (request) => ({
        media: request.media,
        activeTrackIds: request.activeTrackIds,
        playerState: 'PLAYING',
        idleReason: null,
        getEstimatedTime: () => tv.player.currentTime,
        addUpdateListener() {},
        editTracksInfo(edit, done) {
            tv.edits.push(edit.activeTrackIds);
            done();
        },
    });

    const castSession = {
        current: null,
        getCastDevice: () => ({ friendlyName: 'Living room' }),
        getMediaSession: () => castSession.current,
        async loadMedia(request) {
            tv.loads.push(request);

            if (tv.refuse) {
                throw 'load_media_failed';
            }

            castSession.current = mediaSession(request);
            Object.assign(tv.player, { isMediaLoaded: true, isPaused: false, currentTime: request.currentTime });

            return null;
        },
        endSession(stop) {
            tv.calls.push(['endSession', stop]);
            tv.emit('SESSION_ENDED');
        },
    };

    const context = {
        setOptions: (options) => {
            tv.options = options;
        },
        addEventListener: (type, listener) => {
            tv.listeners[type] = listener;
        },
        getCurrentSession: () => tv.session,
    };

    tv.castSession = castSession;
    tv.emit = (sessionState) => {
        if (sessionState === 'SESSION_ENDED') {
            tv.session = null;
            Object.assign(tv.player, { isConnected: false, isMediaLoaded: false, currentTime: 0 });
        } else {
            tv.session = castSession;
            tv.player.isConnected = true;
        }

        tv.listeners.state({ sessionState });
    };
    tv.change = (values = {}, media = {}) => {
        Object.assign(tv.player, values);
        Object.assign(castSession.current ?? {}, media);
        tv.changed();
    };

    return {
        tv,
        framework: {
            CastContext: { getInstance: () => context },
            CastContextEventType: { SESSION_STATE_CHANGED: 'state' },
            SessionState: { SESSION_STARTED: 'SESSION_STARTED', SESSION_RESUMED: 'SESSION_RESUMED', SESSION_ENDED: 'SESSION_ENDED' },
            RemotePlayerEventType: { ANY_CHANGE: 'any' },
            RemotePlayer: class {
                constructor() {
                    Object.assign(this, { isConnected: false, isMediaLoaded: false, isPaused: false, currentTime: 0, volumeLevel: 1, isMuted: false });
                    tv.player = this;
                }
            },
            RemotePlayerController: class {
                addEventListener(type, listener) {
                    tv.changed = listener;
                }

                playOrPause() {
                    tv.calls.push(['playOrPause']);
                }

                seek() {
                    tv.calls.push(['seek', tv.player.currentTime]);
                }

                setVolumeLevel() {
                    tv.calls.push(['volume', tv.player.volumeLevel]);
                }

                muteOrUnmute() {
                    tv.calls.push(['mute']);
                }
            },
        },
    };
}

/** Lets everything that was started run to its end. */
const settle = () => new Promise((resolve) => setImmediate(resolve));

function sender({ sessions = [session()], statuses = [], playlists = [], subtitleStatuses = [], chrome = fakeChromeCast(), fake = fakeFramework(), env = {} } = {}) {
    const log = { created: [], seeks: [], stopped: [], reports: [], released: [], fetched: [], events: [], handedOff: 0, timers: [] };
    const response = (status, body = '') => ({ ok: status === 200, status, text: async () => body, headers: { get: () => '2' } });
    const queue = (list, otherwise) => (list.length > 1 ? list.shift() : list[0] ?? otherwise);
    const controller = new CastController({
        framework: fake.framework,
        chromeCast: chrome,
        fileId: 11,
        current: () => ({ positionMs: 30_000, audioIndex: 1, subtitleId: null }),
        handOff: async () => {
            log.handedOff++;
        },
        trackName: (track) => `track ${track.id}`,
        api: {
            createSession: async (body) => {
                log.created.push(body);

                return queue(sessions);
            },
            seekSession: async (id, position) => log.seeks.push([id, position]),
            sessionStatus: async () => queue(statuses, { status: 'ready', actual_offset_ms: 0 }),
            stopSession: async (id) => log.stopped.push(id),
        },
        reporter: {
            report: (url, position, state) => log.reports.push([url, position, state]),
            release: async (url, position, state) => {
                log.released.push([url, position, state]);

                return true;
            },
        },
        fetch: async (url) => {
            log.fetched.push(url);

            return url.includes('.vtt')
                ? response(queue(subtitleStatuses, 200))
                : response(200, queue(playlists, '#EXTM3U\n#EXTINF:60.0,\nseg00000.m4s\n'));
        },
        sleep: async () => {},
        every: (fn, ms) => log.timers.push({ fn, ms }),
        now: () => 0,
        ...env,
    });

    for (const type of ['released', 'finished', 'notice']) {
        controller.addEventListener(type, (event) => log.events.push([type, event.detail ?? null]));
    }

    controller.start();

    return { controller, log, tv: fake.tv, fake, chrome };
}

async function casting(options) {
    const made = sender(options);
    made.tv.emit('SESSION_STARTED');
    await settle();

    return made;
}

test('every address for the television is complete', () => {
    assert.equal(absoluteUrl(BASE, '/stream/t/file'), `${BASE}stream/t/file`);
    assert.equal(subtitleUrl('/s/5.vtt', 0), '/s/5.vtt');
    assert.equal(subtitleUrl('/s/5.vtt', 14_035), '/s/5.vtt?offset_ms=14035');
});

test('a playlist tells how far the stream has been produced', () => {
    assert.deepEqual(playlist('#EXTM3U\n#EXTINF:6.006,\na\n#EXTINF:4,\nb\n'), { seconds: 10.006, complete: false });
    assert.equal(playlist('#EXTINF:1,\na\n#EXT-X-ENDLIST\n').complete, true);
});

test('a direct file is loaded with its metadata, tracks and position', () => {
    const media = describeSession(session(), { fileId: 11, subtitleId: 5 });
    const request = loadRequest(fakeChromeCast(), media, 30_000, (track) => `name ${track.id}`);

    assert.equal(request.media.contentId, `${BASE}stream/pmsg_a/file`);
    assert.equal(request.media.contentType, 'video/mp4');
    assert.equal(request.media.duration, 600);
    assert.equal(request.media.hlsSegmentFormat, undefined);
    assert.equal(request.media.metadata.title, 'Ember');
    assert.equal(request.media.metadata.images[0].url, `${BASE}stream/pmsg_a/poster`);
    // The image subtitle cannot be sent.
    assert.deepEqual(request.media.tracks.map((t) => [t.trackId, t.trackContentId, t.trackContentType, t.name, t.language]), [
        [5, `${BASE}stream/pmsg_a/subtitles/5.vtt`, 'text/vtt', 'name 5', 'ro'],
    ]);
    assert.deepEqual(request.activeTrackIds, [5]);
    assert.equal(request.currentTime, 30);
});

test('a stream is announced as fMP4 and its times start at the run', () => {
    const media = describeSession(session({ mode: 'remux', url: '/stream/pmsg_a/hls/index.m3u8', cast: { base_url: BASE, title: 'a', subtitle: null, image_url: null } }), { fileId: 11 });
    media.offsetMs = 24_000;
    const request = loadRequest(fakeChromeCast(), media, 30_000, () => 'x');

    assert.equal(request.media.contentType, 'application/x-mpegurl');
    assert.equal(request.media.hlsSegmentFormat, 'fmp4');
    assert.equal(request.media.hlsVideoSegmentFormat, 'fmp4');
    assert.equal(request.media.metadata.images, undefined);
    assert.equal(request.currentTime, 6);
    assert.equal(request.media.tracks[0].trackContentId, `${BASE}stream/pmsg_a/subtitles/5.vtt?offset_ms=24000`);
    assert.deepEqual(request.activeTrackIds, []);
});

const PICTURE = { id: 6, url: null, burn_in: true, language: 'en', forced: false, sdh: false, format: 'hdmv_pgs_subtitle' };

test('a subtitle drawn into the picture is offered but is no track of the television', () => {
    const media = describeSession(session({ subtitles: [PICTURE, session().subtitles[0]] }), { fileId: 11, subtitleId: 6 });
    const request = loadRequest(fakeChromeCast(), media, 0, () => 'x');

    assert.deepEqual(media.subtitles.map((t) => t.id), [6, 5]);
    assert.equal(media.subtitleId, 6);
    assert.deepEqual(request.media.tracks.map((t) => t.trackId), [5]);
    assert.deepEqual(request.activeTrackIds, []);
});

test('choosing or removing a drawn subtitle asks for another session', async () => {
    const withPicture = session({ subtitles: [...session().subtitles.slice(0, 1), PICTURE] });
    const { controller, log, tv } = await casting({ sessions: [withPicture] });

    await controller.setSubtitle(6);
    await settle();
    assert.equal(log.created.at(-1).subtitle_id, 6);

    await controller.setSubtitle(null);
    await settle();
    assert.equal(log.created.at(-1).subtitle_id, null);
    assert.equal(log.created.length, 3);
    assert.deepEqual(tv.edits, []);
});

test('the wish to go on casting is for one page and used once', () => {
    const items = new Map();
    const storage = { getItem: (k) => items.get(k) ?? null, setItem: (k, v) => items.set(k, v), removeItem: (k) => items.delete(k) };

    continueOnTv(storage, 12);
    assert.equal(takeContinue(storage, 12), true);
    assert.equal(takeContinue(storage, 12), false);
    continueOnTv(storage, 12);
    assert.equal(takeContinue(storage, 13), false);
    assert.equal(takeContinue(storage, 12), false);
});

test('choosing a device plays the file there from the local position', async () => {
    const { controller, log, tv } = await casting();

    assert.deepEqual(tv.options, { receiverApplicationId: 'CC1AD845', autoJoinPolicy: 'origin_scoped' });
    assert.deepEqual(log.created, [{ media_file_id: 11, target: 'cast', start_ms: 30_000, audio_stream_index: 1, subtitle_id: null }]);
    assert.equal(log.handedOff, 1);
    assert.equal(tv.loads[0].currentTime, 30);
    assert.equal(controller.active, true);
    assert.equal(controller.deviceName, 'Living room');
});

test('opening a page casts nothing until the viewer asks', async () => {
    const { controller, log, tv } = sender();
    tv.emit('SESSION_RESUMED');
    await settle();

    assert.deepEqual(log.created, []);
    assert.equal(controller.connected, true);
    assert.equal(controller.active, false);

    await controller.load();
    assert.equal(log.created.length, 1);
});

test('a page reached from the one that cast goes on casting', async () => {
    const { log, tv } = sender({ env: { resumeWanted: true } });
    tv.emit('SESSION_RESUMED');
    await settle();

    assert.equal(log.created.length, 1);
});

test('a page opened while the television plays this file takes it over', async () => {
    const first = await casting();
    first.tv.change({ currentTime: 45 });

    const second = sender({ fake: fakeFramework(), env: {} });
    second.tv.emit('SESSION_RESUMED');
    // The television still holds what the first page sent.
    second.tv.castSession.current = first.tv.castSession.current;
    Object.assign(second.tv.player, { isMediaLoaded: true, currentTime: 45 });
    second.tv.changed();
    second.tv.castSession.current.getEstimatedTime = () => 45;
    second.tv.changed();

    assert.equal(second.controller.active, true);
    assert.equal(second.controller.positionMs, 45_000);
    assert.equal(second.log.handedOff, 1);
    assert.deepEqual(second.log.created, []);
});

test('media on the television with values the server never issues is left alone', async () => {
    const first = await casting();
    const good = first.tv.castSession.current.media.customData.pms;
    const hostile = [
        { sessionId: '../devices/7' }, { sessionId: 'a?b' }, { sessionId: 'a/seek' }, { sessionId: 7 },
        { url: '/api/v1/titles/1/watched' }, { url: '/stream/../api/v1/file' }, { url: 'https://evil.example/stream/a/file' },
        { base: 'javascript:alert(1)' }, { base: 'nonsense' },
        { subtitles: [{ id: 5, url: '/api/v1/devices' }] }, { subtitles: 'x' }, { offsetMs: '0' },
    ];

    for (const over of hostile) {
        const second = sender({ fake: fakeFramework() });
        second.tv.emit('SESSION_RESUMED');
        const current = { ...first.tv.castSession.current, media: { customData: { pms: { ...good, ...over } } } };
        second.tv.castSession.current = current;
        second.tv.changed();
        await settle();

        assert.equal(second.controller.active, false, JSON.stringify(over));
        assert.equal(second.log.handedOff, 0, JSON.stringify(over));

        await second.controller.load();
        assert.deepEqual(second.log.released, [], JSON.stringify(over));
        assert.deepEqual(second.log.stopped, [], JSON.stringify(over));
    }
});

test('the position is reported while playing, on pause and when the page is left', async () => {
    const { controller, log, tv } = await casting();
    const report = log.timers.find((t) => t.ms === 10_000).fn;

    tv.change({ currentTime: 40 });
    report();
    tv.change({ isPaused: true });
    report();
    controller.leaving();

    assert.deepEqual(log.reports, [
        ['/stream/pmsg_a/file', 40_000, 'playing'],
        ['/stream/pmsg_a/file', 40_000, 'paused'],
        ['/stream/pmsg_a/file', 40_000, 'paused'],
    ]);
    assert.deepEqual(log.released, []);
});

test('controls go to the television', async () => {
    const { controller, tv } = await casting();

    controller.playPause();
    await controller.seek(100_000);
    controller.setVolume(2);
    controller.toggleMute();

    assert.deepEqual(tv.calls, [['playOrPause'], ['seek', 100], ['volume', 1], ['mute']]);
    assert.equal(controller.positionMs, 100_000);
});

test('stopping reports the last position, ends the session and hands back', async () => {
    const { controller, log, tv } = await casting();
    tv.change({ currentTime: 90 });
    controller.stop();
    await settle();

    assert.deepEqual(tv.calls, [['endSession', true]]);
    assert.deepEqual(log.released, [['/stream/pmsg_a/file', 90_000, 'paused']]);
    assert.deepEqual(log.events, [['released', { positionMs: 90_000 }]]);
    assert.equal(controller.active, false);
});

test('the end of the file is reported once and offered to the page', async () => {
    const { controller, log, tv } = await casting();
    tv.change({}, { playerState: 'IDLE', idleReason: 'FINISHED' });
    tv.changed();
    await settle();

    assert.deepEqual(log.released, [['/stream/pmsg_a/file', 600_000, 'ended']]);
    assert.deepEqual(log.events, [['finished', null]]);
    assert.equal(controller.active, false);
});

test('a stop with the television remote hands the file back where it was', async () => {
    const { controller, log, tv } = await casting();
    tv.change({ currentTime: 75 });
    tv.change({}, { playerState: 'IDLE', idleReason: 'CANCELLED' });
    await settle();

    assert.deepEqual(log.released, [['/stream/pmsg_a/file', 75_000, 'paused']]);
    assert.deepEqual(log.events, [['released', { positionMs: 75_000 }]]);
    assert.equal(controller.active, false);
});

test('a position that is not known is not reported over the stored one', async () => {
    const { controller, log, tv } = sender({ env: { current: () => ({ positionMs: 0, audioIndex: null, subtitleId: null }) } });
    tv.emit('SESSION_STARTED');
    await settle();
    controller.stop();
    await settle();

    assert.deepEqual(log.released, []);
    assert.deepEqual(log.stopped, ['sid-1']);
});

test('a stream waits for its run and seeks outside it ask the server for a new one', async () => {
    const stream = session({ mode: 'remux', url: '/stream/pmsg_a/hls/index.m3u8' });
    const { controller, log, tv } = await casting({
        sessions: [stream],
        statuses: [{ status: 'created', actual_offset_ms: null }, { status: 'ready', actual_offset_ms: 28_000 }, { status: 'ready', actual_offset_ms: 298_000 }],
    });

    assert.equal(tv.loads[0].currentTime, 2);

    // Inside the 60 s produced so far: the television seeks by itself.
    await controller.seek(50_000);
    assert.deepEqual(log.seeks, []);
    assert.deepEqual(tv.calls, [['seek', 22]]);

    await controller.seek(300_000);
    assert.deepEqual(log.seeks, [['sid-1', 300_000]]);
    assert.equal(tv.loads.length, 2);
    assert.equal(tv.loads[1].currentTime, 2);
    assert.equal(tv.loads[1].media.tracks[0].trackContentId, `${BASE}stream/pmsg_a/subtitles/5.vtt?offset_ms=298000`);
});

test('another audio track starts another session at the same position', async () => {
    const { controller, log, tv } = await casting({
        sessions: [session(), session({ id: 'sid-2', url: '/stream/pmsg_b/file' })],
    });
    tv.change({ currentTime: 70 });
    await controller.setAudio(2);

    assert.deepEqual(log.released, [['/stream/pmsg_a/file', 70_000, 'paused']]);
    assert.equal(log.created[1].audio_stream_index, 2);
    assert.equal(log.created[1].start_ms, 70_000);
    assert.equal(tv.loads.length, 2);
});

test('subtitles are switched on the television once they are converted', async () => {
    const { controller, log, tv } = await casting({ subtitleStatuses: [503, 200] });

    await controller.setSubtitle(5);
    assert.equal(controller.media.subtitleId, 5);
    await controller.setSubtitle(null);

    assert.deepEqual(tv.edits, [[5], []]);
    assert.equal(log.fetched.filter((url) => url.includes('.vtt')).length, 2);
});

test('subtitles that cannot be converted are not switched on', async () => {
    const { controller, log, tv } = await casting({ subtitleStatuses: [404] });
    await controller.setSubtitle(5);

    assert.deepEqual(tv.edits, []);
    assert.equal(log.events[0][1].code, 'subtitleFailed');
});

test('a refused load ends the session and gives the file back to the page', async () => {
    const fake = fakeFramework();
    fake.tv.refuse = true;
    const { controller, log } = await casting({ fake });

    assert.deepEqual(log.stopped, ['sid-1']);
    assert.deepEqual(log.events, [['notice', { code: 'loadFailed', message: '' }], ['released', { positionMs: 30_000 }]]);
    assert.equal(controller.active, false);
});

test('something else on the television hands the file back without ending its session', async () => {
    const { controller, log, tv } = await casting();
    tv.change({}, { media: { contentId: 'https://elsewhere.example/v.mp4' } });

    assert.equal(controller.active, false);
    assert.deepEqual(log.events, [['released', { positionMs: 30_000 }]]);
});
