// Playback of one scanned file in a <video> element: the session, the source
// (file or HLS run) and the mapping between the element's clock and the time in
// the file, which differ while a stream starts part way through.
//
// Events: "loading" (detail: why), "ready" (a source is attached) and
// "failure" (detail: {code, message, convertible, status}).

import { ApiError, createSession, seekSession, sessionStatus, stopSession } from './api.js';
import { detectCapabilities, hasMediaSource } from './capabilities.js';

const RUN_TIMEOUT_MS = 60_000;
const KEEP_ALIVE_MS = 240_000;
const RECOVERY_PAUSE_MS = 60_000;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const failure = (code) => Object.assign(new Error(code), { code });

// Thrown inside an operation that a newer one has replaced.
const REPLACED = Symbol('replaced');

let hlsLibrary;

function loadHls(url) {
    hlsLibrary ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url;
        script.onload = () => resolve(window.Hls);
        script.onerror = () => {
            hlsLibrary = undefined;
            reject(failure('playback_failed'));
        };
        document.head.append(script);
    });

    return hlsLibrary;
}

export class Playback extends EventTarget {
    session = null;
    audioIndex = null;
    subtitleId = null;
    compatible = false;
    ready = false;

    #video;
    #fileId;
    #hlsUrl;
    #hls = null;
    #operation = 0;
    #offsetMs = 0;
    #runStart = 0;
    #target = 0;
    #recoveredAt = -Infinity;

    #release;

    /**
     * @param {(session: object, positionMs: number) => ?Promise<boolean>} [options.release]
     *        sends the last progress report of a session that is being closed and
     *        ends it in the same request; null when there is nothing to report,
     *        false when it did not get through
     */
    constructor(video, { fileId, hlsUrl, startMs, release = () => null }) {
        super();
        this.#video = video;
        this.#fileId = fileId;
        this.#hlsUrl = hlsUrl;
        this.#target = startMs;
        this.#release = release;

        // With hls.js attached, its own error events say more.
        video.addEventListener('error', () => {
            if (this.ready && !this.#hls) {
                this.#fault(video.error?.code);
            }
        });
        setInterval(() => this.#keepAlive(), KEEP_ALIVE_MS);
    }

    get streaming() {
        return this.session !== null && this.session.mode !== 'direct';
    }

    /** Position in the file; while a source is being prepared, where it will begin. */
    get positionMs() {
        if (!this.ready) {
            return this.#target;
        }

        return Math.max(0, Math.round(this.#offsetMs + (this.#video.currentTime - this.#runStart) * 1000));
    }

    get durationMs() {
        if (this.session?.duration_ms) {
            return this.session.duration_ms;
        }

        return !this.streaming && Number.isFinite(this.#video.duration) ? Math.round(this.#video.duration * 1000) : 0;
    }

    /** Seconds to add to a cue time in the file to place it on the element's clock. */
    get cueShift() {
        return this.#runStart - this.#offsetMs / 1000;
    }

    /** Starts a new session, for the first time or after a change that needs one. */
    async open(positionMs = this.positionMs, { autoplay = true } = {}) {
        const operation = this.#begin(positionMs, 'opening');

        try {
            await this.close();
            this.#check(operation);

            const session = await createSession({
                media_file_id: this.#fileId,
                target: 'browser',
                start_ms: Math.round(this.#target),
                audio_stream_index: this.audioIndex,
                subtitle_id: this.subtitleId,
                capabilities: detectCapabilities(this.#video, this.compatible),
            });

            if (operation !== this.#operation) {
                stopSession(session.id);
                return;
            }

            this.session = session;

            if (session.mode === 'direct') {
                await this.#attachFile(operation);
            } else {
                await this.#attachRun(operation);
            }

            this.#finish(autoplay);
        } catch (error) {
            this.#report(operation, error);
        }
    }

    /** Moves to a position in the file. */
    async seek(positionMs) {
        const duration = this.durationMs;
        const target = Math.round(Math.max(0, duration ? Math.min(positionMs, duration - 1000) : positionMs));

        if (this.session === null) {
            // A session being created starts at the latest target.
            this.#target = target;
            return;
        }

        if (!this.streaming) {
            if (this.ready) {
                this.#video.currentTime = target / 1000;
            } else {
                this.#target = target;
            }

            return;
        }

        const local = this.#runStart + (target - this.#offsetMs) / 1000;

        // Inside what has been produced, the element seeks by itself.
        if (this.ready && local >= this.#runStart - 0.25 && local <= this.#producedEnd() - 0.5) {
            this.#video.currentTime = Math.max(local, this.#runStart);
            return;
        }

        const autoplay = !this.#video.paused || !this.ready;
        const operation = this.#begin(target, 'seeking');

        try {
            this.#detach();
            await seekSession(this.session.id, target);
            this.#check(operation);
            await this.#attachRun(operation);
            this.#finish(autoplay);
        } catch (error) {
            this.#report(operation, error);
        }
    }

    /** Ends the session, which frees its stream slot at once. */
    async close() {
        const session = this.session;
        const position = this.positionMs;
        this.session = null;
        this.#detach();

        if (!session) {
            return;
        }

        const released = this.#release(session, position);

        // Without a report the stop is sent at once: the page may be going away.
        await (released === null ? stopSession(session.id) : released.then((done) => done || stopSession(session.id)));
    }

    /** For leaving the page: remembers the position and drops everything. */
    suspend() {
        const position = this.positionMs;
        this.#operation++;
        const closing = this.close();
        this.#target = position;

        return closing;
    }

    #begin(target, reason) {
        this.#target = target;
        this.ready = false;
        this.dispatchEvent(new CustomEvent('loading', { detail: reason }));

        return ++this.#operation;
    }

    #check(operation) {
        if (operation !== this.#operation) {
            throw REPLACED;
        }
    }

    #finish(autoplay) {
        this.ready = true;
        this.dispatchEvent(new CustomEvent('ready'));

        if (autoplay) {
            // Refused without a recent click: the big play button stays.
            this.#video.play().catch(() => {});
        }
    }

    async #attachFile(operation) {
        this.#offsetMs = 0;
        this.#runStart = 0;
        this.#video.src = this.session.url;
        await this.#until(operation, () => this.#video.readyState >= HTMLMediaElement.HAVE_METADATA);
        this.#video.currentTime = this.#target / 1000;
    }

    async #attachRun(operation) {
        const status = await this.#waitForRun(operation);
        this.#offsetMs = status.actual_offset_ms;
        let firstPicture = null;

        if (hasMediaSource()) {
            const Hls = await loadHls(this.#hlsUrl);
            this.#check(operation);

            if (!Hls.isSupported()) {
                throw failure('hls_unsupported');
            }

            // A growing playlist would otherwise begin at its newest end.
            this.#hls = new Hls({ startPosition: 0 });
            this.#hls.on(Hls.Events.ERROR, (event, data) => this.#hlsError(Hls, operation, data));
            this.#hls.on(Hls.Events.FRAG_PARSED, (event, { frag }) => {
                const picture = frag.elementaryStreams.video ?? frag.elementaryStreams.audiovideo;

                if (frag.start === 0 && picture) {
                    firstPicture = picture.startPTS;
                }
            });
            this.#hls.loadSource(this.session.url);
            this.#hls.attachMedia(this.#video);
        } else if (this.#video.canPlayType('application/vnd.apple.mpegurl') !== '') {
            this.#video.src = this.session.url;
        } else {
            throw failure('hls_unsupported');
        }

        await this.#until(operation, () => this.#video.buffered.length > 0);
        // The picture at actual_offset_ms sits at the run's first video timestamp,
        // a little after zero (docs/STREAMING.md §5). Only hls.js reports it.
        this.#runStart = firstPicture ?? this.#video.buffered.start(0);

        // The run begins at the keyframe before the target: go on to the target itself.
        const local = this.#runStart + (this.#target - this.#offsetMs) / 1000;

        if (local > this.#runStart + 0.25) {
            await this.#until(operation, () => this.#producedEnd() >= local + 0.25, 15_000).catch((error) => {
                if (error === REPLACED) {
                    throw error;
                }
            });
            this.#video.currentTime = Math.max(this.#runStart, Math.min(local, this.#producedEnd() - 0.25));
        } else {
            this.#video.currentTime = this.#runStart;
        }
    }

    /** Asking for the playlist starts a waiting stream; the status says where it begins. */
    async #waitForRun(operation) {
        const deadline = Date.now() + RUN_TIMEOUT_MS;
        const { id, url } = this.session;

        while (Date.now() < deadline) {
            const playlist = await fetch(url, { cache: 'no-store' });
            const status = await sessionStatus(id);
            this.#check(operation);

            if (status.status === 'failed') {
                throw failure('stream_failed');
            }

            if (playlist.ok && status.actual_offset_ms !== null) {
                return status;
            }

            await sleep(700);
            this.#check(operation);
        }

        throw failure('stream_timeout');
    }

    async #until(operation, condition, timeout = RUN_TIMEOUT_MS) {
        const deadline = Date.now() + timeout;

        while (!condition()) {
            if (!this.#hls && this.#video.error) {
                throw Object.assign(failure('media_error'), { mediaError: this.#video.error.code });
            }

            if (Date.now() > deadline) {
                throw failure('stream_timeout');
            }

            await sleep(100);
            this.#check(operation);
        }
    }

    #producedEnd() {
        const { seekable, buffered, duration } = this.#video;

        if (Number.isFinite(duration)) {
            return duration;
        }

        const ranges = seekable.length ? seekable : buffered;

        return ranges.length ? ranges.end(ranges.length - 1) : 0;
    }

    #detach() {
        this.ready = false;
        this.#hls?.destroy();
        this.#hls = null;

        if (this.#video.hasAttribute('src')) {
            this.#video.removeAttribute('src');
            this.#video.load();
        }
    }

    #report(operation, error) {
        if (error === REPLACED || operation !== this.#operation) {
            return;
        }

        if (error.code === 'media_error') {
            this.#fault(error.mediaError);
            return;
        }

        this.#fail(error);
    }

    #fail(error, convertible = false) {
        this.#target = this.positionMs;
        this.#operation++;
        // Retrying starts afresh; until then no stream slot stays taken.
        this.close();
        this.dispatchEvent(new CustomEvent('failure', {
            detail: {
                code: error.code || 'playback_failed',
                message: error instanceof ApiError ? error.message : '',
                status: error.status ?? 0,
                convertible,
            },
        }));
    }

    #hlsError(Hls, operation, data) {
        if (!data.fatal || operation !== this.#operation) {
            return;
        }

        const decoding = data.type === Hls.ErrorTypes.MEDIA_ERROR;
        this.#fault(decoding ? 3 : 2);
    }

    /** A source stopped working: the grant ended, the network failed or the browser cannot decode it. */
    async #fault(mediaError) {
        const position = this.positionMs;
        const operation = this.#operation;
        const autoplay = !this.ready || !this.#video.paused;
        let gone = false;

        if (this.session) {
            try {
                await sessionStatus(this.session.id);
            } catch (error) {
                if (error.status === 401 || error.status === 403) {
                    this.#fail(error);
                    return;
                }

                gone = error.status === 404;
            }
        }

        if (operation !== this.#operation) {
            return;
        }

        // MEDIA_ERR_DECODE and MEDIA_ERR_SRC_NOT_SUPPORTED
        const undecodable = !gone && (mediaError === 3 || mediaError === 4);
        this.#target = position;

        if (undecodable) {
            // Only the original file has an alternative: a stream of it. A stream
            // that fails to decode would be built the same way again.
            this.#fail(failure('unsupported_media'), !this.streaming && !this.compatible);
        } else if (Date.now() - this.#recoveredAt > RECOVERY_PAUSE_MS) {
            this.#recoveredAt = Date.now();
            this.open(position, { autoplay });
        } else {
            this.#fail(failure('playback_failed'));
        }
    }

    // While something plays, the profile stays unlocked and an ended grant is noticed.
    async #keepAlive() {
        if (!this.ready || this.#video.paused) {
            return;
        }

        try {
            await sessionStatus(this.session.id);
        } catch (error) {
            if (error.status === 404) {
                this.open(this.positionMs);
            }
        }
    }
}
