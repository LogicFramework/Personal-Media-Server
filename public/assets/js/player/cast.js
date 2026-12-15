// The sender side of Google Cast with the Default Media Receiver
// (docs/STREAMING.md §9): creating cast sessions, putting them on the television,
// controlling it and reporting the position while connected. Everything outside
// is passed in, so that it runs without a Cast device or a browser.
//
// Events: "change" (something shown may differ), "notice" ({code, message}),
// "released" ({positionMs}: this page's file is no longer on the television, so
// the local player takes over again) and "finished" (the television reached the end).

import { describeSession, isSessionMedia, loadRequest, playlist, subtitleUrl } from './cast-media.js';

const REPORT_MS = 10_000;
const KEEP_ALIVE_MS = 240_000;
const RUN_TIMEOUT_MS = 60_000;
const CONVERSION_TIMEOUT_MS = 900_000;

// Thrown inside an operation that a newer one has replaced.
const REPLACED = Symbol('replaced');

const failure = (code) => Object.assign(new Error(code), { code });

/** Whether a subtitle of the session is part of the picture itself. */
const isBurned = (media, id) => media.subtitles.some((track) => track.id === id && track.burn_in);

export class CastController extends EventTarget {
    busy = null;
    connected = false;

    #env;
    /** What this sender believes is on the television, of this file or another. */
    #media = null;
    #positionMs = 0;
    #paused = false;
    #operation = 0;
    #handedOff = false;
    #player = null;
    #controller = null;
    #watched = new WeakSet();

    /**
     * @param {object} env
     * @param {object} env.framework cast.framework
     * @param {object} env.chromeCast chrome.cast
     * @param {{createSession, seekSession, sessionStatus, stopSession}} env.api
     * @param {object} env.reporter a ProgressReporter
     * @param {number} env.fileId the file of this page
     * @param {() => {positionMs: number, audioIndex: ?number, subtitleId: ?number}} env.current
     * @param {() => Promise<unknown>} env.handOff ends local playback
     * @param {(track: object, index: number) => string} env.trackName
     * @param {boolean} [env.resumeWanted] another page asked to go on casting here
     */
    constructor(env) {
        super();
        this.#env = {
            fetch: (url, options) => fetch(url, options),
            sleep: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
            every: (fn, ms) => setInterval(fn, ms),
            now: () => Date.now(),
            resumeWanted: false,
            ...env,
        };
    }

    start() {
        const { framework, chromeCast, every } = this.#env;
        const context = framework.CastContext.getInstance();

        context.setOptions({
            receiverApplicationId: chromeCast.media.DEFAULT_MEDIA_RECEIVER_APP_ID,
            // Pages of this server join the session that one of them started.
            autoJoinPolicy: chromeCast.AutoJoinPolicy.ORIGIN_SCOPED,
        });

        this.#player = new framework.RemotePlayer();
        this.#controller = new framework.RemotePlayerController(this.#player);
        this.#controller.addEventListener(framework.RemotePlayerEventType.ANY_CHANGE, () => this.#sync());
        context.addEventListener(framework.CastContextEventType.SESSION_STATE_CHANGED, ({ sessionState }) => {
            const states = framework.SessionState;

            if (sessionState === states.SESSION_STARTED) {
                this.#joined(true);
            } else if (sessionState === states.SESSION_RESUMED) {
                this.#joined(this.#env.resumeWanted);
            } else if (sessionState === states.SESSION_ENDED) {
                this.#ended();
            }
        });

        every(() => this.#reportPlaying(), REPORT_MS);
        every(() => this.#keepAlive(), KEEP_ALIVE_MS);

        // A session joined before the listeners were there.
        if (context.getCurrentSession() && !this.connected) {
            this.#joined(this.#env.resumeWanted);
        }
    }

    /** The television shows, or is being given, the file of this page. */
    get active() {
        return this.busy !== null || this.#own() !== null;
    }

    get media() {
        return this.#own();
    }

    get deviceName() {
        return this.#session()?.getCastDevice?.()?.friendlyName ?? '';
    }

    get positionMs() {
        return this.#positionMs;
    }

    get durationMs() {
        return this.#own()?.durationMs ?? 0;
    }

    get paused() {
        return this.#paused;
    }

    get volume() {
        return this.#player?.volumeLevel ?? 1;
    }

    get muted() {
        return this.#player?.isMuted ?? false;
    }

    /** Puts the file of this page on the television. Only ever called for a viewer's action. */
    async load(from = this.#env.current(), reason = 'starting') {
        const { api, fileId, handOff } = this.#env;
        const castSession = this.#session();

        if (!castSession) {
            return;
        }

        const operation = ++this.#operation;
        const previous = this.#media ?? this.#onTv();
        const positionMs = Math.max(0, Math.round(from.positionMs));
        let session = null;

        this.busy = reason;
        this.#media = null;
        this.#handedOff = true;
        this.#positionMs = positionMs;
        this.#changed();

        try {
            // Ending local playback first frees its stream slot for the television.
            await handOff();

            if (previous) {
                await this.#release(previous, previous.fileId === fileId ? positionMs : this.#tvPosition(previous), 'paused');
            }

            this.#check(operation);
            session = await api.createSession({
                media_file_id: fileId,
                target: 'cast',
                start_ms: positionMs,
                audio_stream_index: from.audioIndex,
                subtitle_id: from.subtitleId,
            });
            this.#check(operation);

            const media = describeSession(session, { fileId, subtitleId: from.subtitleId });

            if (media.mode !== 'direct') {
                media.offsetMs = await this.#waitForRun(operation, media, positionMs);
            }

            if (media.subtitleId !== null && !isBurned(media, media.subtitleId)
                && !(await this.#subtitleReady(operation, media, media.subtitleId))) {
                media.subtitleId = null;
                this.#notice('subtitleFailed');
            }

            await this.#send(castSession, media, positionMs);
            this.#check(operation);
            this.#media = media;
            this.busy = null;
            this.#paused = false;
            this.#watch();
            this.#changed();
        } catch (error) {
            if (session) {
                api.stopSession(session.id);
            }

            this.#fail(operation, error);
        }
    }

    playPause() {
        if (this.#own() && !this.busy) {
            this.#controller.playOrPause();
        }
    }

    skip(seconds) {
        return this.seek(this.#positionMs + seconds * 1000);
    }

    /** Moves to a position in the file, asking for a new run when the stream does not reach it. */
    async seek(positionMs) {
        const media = this.#own();

        if (!media || this.busy) {
            return;
        }

        const end = media.durationMs ? media.durationMs - 1000 : Infinity;
        const target = Math.round(Math.max(0, Math.min(positionMs, end)));
        const operation = ++this.#operation;

        try {
            if (media.mode === 'direct' || await this.#produced(media, target)) {
                this.#check(operation);
                this.#player.currentTime = (target - media.offsetMs) / 1000;
                this.#controller.seek();
                this.#positionMs = target;
                this.#report(this.#paused ? 'paused' : 'playing');
                this.#changed();

                return;
            }

            this.#check(operation);
            this.busy = 'seeking';
            this.#positionMs = target;
            this.#changed();
            await this.#env.api.seekSession(media.sessionId, target);
            this.#check(operation);
            media.offsetMs = await this.#waitForRun(operation, media, target);
            await this.#send(this.#session(), media, target);
            this.#check(operation);
            this.busy = null;
            this.#watch();
            this.#report('playing');
            this.#changed();
        } catch (error) {
            if (error !== REPLACED && operation === this.#operation) {
                this.#media = null;
                this.#release(media, target, 'paused');
            }

            this.#fail(operation, error);
        }
    }

    setVolume(level) {
        this.#player.volumeLevel = Math.min(1, Math.max(0, level));
        this.#controller.setVolumeLevel();
    }

    toggleMute() {
        this.#controller.muteOrUnmute();
    }

    /** Another audio track means another session at the same position. */
    setAudio(index) {
        const media = this.#own();

        if (media && !this.busy && index !== media.audioIndex) {
            return this.load({ positionMs: this.#positionMs, audioIndex: index, subtitleId: media.subtitleId });
        }

        return undefined;
    }

    async setSubtitle(id) {
        const media = this.#own();
        const operation = this.#operation;

        if (!media || this.busy || id === media.subtitleId) {
            return;
        }

        // A picture subtitle is part of the video: adding or removing it needs a new session.
        if (isBurned(media, id) || isBurned(media, media.subtitleId)) {
            await this.load({ positionMs: this.#positionMs, audioIndex: media.audioIndex, subtitleId: id });

            return;
        }

        const ready = id === null || await this.#subtitleReady(operation, media, id).catch(() => false);
        const tv = this.#mediaSession();

        if (media !== this.#media) {
            return;
        }

        if (!ready || !tv) {
            this.#notice('subtitleFailed');
            this.#changed();

            return;
        }

        const { chromeCast } = this.#env;
        tv.editTracksInfo(
            new chromeCast.media.EditTracksInfoRequest(id === null ? [] : [id]),
            () => {
                media.subtitleId = id;
                this.#changed();
            },
            () => {
                this.#notice('subtitleFailed');
                this.#changed();
            },
        );
    }

    /** Stops the television. The position is reported when the session has ended. */
    stop() {
        this.#session()?.endSession(true);
    }

    /** The page is hidden or left: the television plays on, with one last report. */
    leaving() {
        if (this.#own() && !this.busy) {
            this.#report(this.#paused ? 'paused' : 'playing');
        }
    }

    #own() {
        return this.#media?.fileId === this.#env.fileId ? this.#media : null;
    }

    #session() {
        return this.#env.framework.CastContext.getInstance().getCurrentSession() ?? null;
    }

    #mediaSession() {
        return this.#session()?.getMediaSession() ?? null;
    }

    /** What the television says it plays, when it is something of this server. */
    #onTv() {
        const media = this.#mediaSession()?.media?.customData?.pms;

        return isSessionMedia(media) ? media : null;
    }

    #tvPosition(media) {
        const seconds = this.#mediaSession()?.getEstimatedTime?.() ?? 0;

        return Math.round(media.offsetMs + seconds * 1000);
    }

    /** @param {boolean} load whether the viewer asked for this file on the television */
    #joined(load) {
        this.connected = true;
        this.#env.resumeWanted = false;

        if (load) {
            this.load();
        } else {
            this.#sync();
        }
    }

    #ended() {
        const media = this.#media;

        this.#operation++;
        this.connected = false;
        this.busy = null;
        this.#media = null;

        if (media) {
            this.#release(media, this.#positionMs, 'paused');
        }

        this.#giveBack();
        this.#changed();
    }

    // The view is updated first: what the local player shows next must stay.
    #giveBack() {
        this.#changed();

        if (this.#handedOff) {
            this.#handedOff = false;
            this.dispatchEvent(new CustomEvent('released', { detail: { positionMs: this.#positionMs } }));
        }
    }

    /** Reads what the television reports. */
    #sync() {
        if (!this.connected || this.busy || !this.#player.isConnected) {
            this.#changed();

            return;
        }

        const tv = this.#mediaSession();
        const media = this.#media;

        if (!media) {
            this.#adopt(tv);
        } else if (tv?.media?.contentId && tv.media.contentId !== new URL(media.url, media.base).href) {
            // Another sender, or another page, put something else on the television.
            const own = media === this.#own();
            this.#media = null;

            if (own) {
                this.#giveBack();
            }
        } else if (tv) {
            this.#follow(media, tv);
        }

        this.#changed();
    }

    /** A page opened while the television plays: takes over what is there. */
    #adopt(tv) {
        const media = this.#onTv();
        const { chromeCast, fileId, handOff } = this.#env;

        if (!media || tv.playerState === chromeCast.media.PlayerState.IDLE) {
            return;
        }

        this.#media = media;
        media.subtitleId = isBurned(media, media.subtitleId) ? media.subtitleId : tv.activeTrackIds?.[0] ?? null;
        this.#paused = tv.playerState === chromeCast.media.PlayerState.PAUSED;
        this.#positionMs = this.#tvPosition(media);
        this.#watch();

        if (media.fileId === fileId) {
            this.#handedOff = true;
            handOff();
        }
    }

    #follow(media, tv) {
        const { chromeCast } = this.#env;

        if (tv.playerState === chromeCast.media.PlayerState.IDLE) {
            if (tv.idleReason === chromeCast.media.IdleReason.FINISHED) {
                this.#finished(media);
            } else if ([chromeCast.media.IdleReason.ERROR, chromeCast.media.IdleReason.CANCELLED].includes(tv.idleReason)) {
                // Cancelled: stopped with the television's own remote control.
                const own = media === this.#own();
                this.#media = null;
                this.#release(media, this.#positionMs, 'paused');

                if (own) {
                    if (tv.idleReason === chromeCast.media.IdleReason.ERROR) {
                        this.#notice('playFailed');
                    }

                    this.#giveBack();
                }
            }

            return;
        }

        if (this.#player.isMediaLoaded) {
            this.#positionMs = Math.round(media.offsetMs + this.#player.currentTime * 1000);
        }

        if (this.#paused !== this.#player.isPaused) {
            this.#paused = this.#player.isPaused;
            this.#report(this.#paused ? 'paused' : 'playing');
        }
    }

    #finished(media) {
        const own = media === this.#own();
        this.#media = null;
        this.#positionMs = media.durationMs;
        this.#release(media, media.durationMs, 'ended');
        // A later disconnect starts the local player at the beginning.
        this.#positionMs = 0;

        if (own) {
            this.dispatchEvent(new CustomEvent('finished'));
        }
    }

    // The remote player forgets a media session that ended; the session itself says why.
    #watch() {
        const tv = this.#mediaSession();

        if (tv && !this.#watched.has(tv)) {
            this.#watched.add(tv);
            tv.addUpdateListener?.(() => this.#sync());
        }
    }

    #reportPlaying() {
        if (this.connected && !this.busy && this.#media && !this.#paused) {
            this.#report('playing');
        }
    }

    #report(state) {
        if (this.#media) {
            this.#env.reporter.report(this.#media.url, this.#positionMs, state);
        }
    }

    /** The last report of a cast session, which also ends it on the server. */
    async #release(media, positionMs, state) {
        // An unknown position must not overwrite where the profile really stopped.
        const done = positionMs > 0 && await this.#env.reporter.release(media.url, positionMs, state);

        if (!done) {
            await this.#env.api.stopSession(media.sessionId);
        }
    }

    // Keeps the profile unlocked while something plays.
    #keepAlive() {
        if (this.connected && this.#media && !this.#paused) {
            this.#env.api.sessionStatus(this.#media.sessionId).catch(() => {});
        }
    }

    async #send(castSession, media, positionMs) {
        const request = loadRequest(this.#env.chromeCast, media, positionMs, this.#env.trackName);
        let error;

        try {
            error = await castSession.loadMedia(request);
        } catch (refused) {
            error = refused;
        }

        if (error) {
            throw failure('loadFailed');
        }
    }

    /** Asking for the playlist starts a waiting stream; the status says where it begins. */
    async #waitForRun(operation, media, positionMs) {
        const { api, fetch: request, sleep, now } = this.#env;
        const deadline = now() + RUN_TIMEOUT_MS;
        let offset = null;

        while (now() < deadline) {
            const response = await request(media.url, { cache: 'no-store' });
            const status = await api.sessionStatus(media.sessionId);
            this.#check(operation);

            if (status.status === 'failed') {
                throw failure('stream_failed');
            }

            if (response.ok && status.actual_offset_ms !== null) {
                offset = status.actual_offset_ms;
                const { seconds, complete } = playlist(await response.text());

                // The run begins at the keyframe before the position: wait until it is reached.
                if (complete || offset + seconds * 1000 > positionMs) {
                    return offset;
                }
            }

            await sleep(700);
            this.#check(operation);
        }

        if (offset !== null) {
            return offset;
        }

        throw failure('stream_timeout');
    }

    async #produced(media, positionMs) {
        if (positionMs < media.offsetMs) {
            return false;
        }

        const response = await this.#env.fetch(media.url, { cache: 'no-store' });

        if (!response.ok) {
            return false;
        }

        const { seconds } = playlist(await response.text());

        return positionMs <= media.offsetMs + seconds * 1000 - 1000;
    }

    /** A worker converts on first use; the television must not be sent a file that is not there. */
    async #subtitleReady(operation, media, id) {
        const track = media.subtitles.find((t) => t.id === id);

        if (!track) {
            return false;
        }

        const { fetch: request, sleep, now } = this.#env;
        const deadline = now() + CONVERSION_TIMEOUT_MS;

        while (now() < deadline) {
            const response = await request(subtitleUrl(track.url, media.offsetMs), { cache: 'no-store' });
            this.#check(operation);

            if (response.ok) {
                return true;
            }

            if (response.status !== 503) {
                break;
            }

            await sleep(1000 * (Number(response.headers.get('Retry-After')) || 1));
            this.#check(operation);
        }

        return false;
    }

    #check(operation) {
        if (operation !== this.#operation) {
            throw REPLACED;
        }
    }

    #fail(operation, error) {
        if (error === REPLACED || operation !== this.#operation) {
            return;
        }

        this.busy = null;
        // An ApiError carries the server's own words.
        this.#notice(error.code || 'loadFailed', error.status ? error.message : '');
        this.#giveBack();
        this.#changed();
    }

    #notice(code, message = '') {
        this.dispatchEvent(new CustomEvent('notice', { detail: { code, message } }));
    }

    #changed() {
        this.dispatchEvent(new CustomEvent('change'));
    }
}
