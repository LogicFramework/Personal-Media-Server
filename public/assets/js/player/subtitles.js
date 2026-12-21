// One subtitle at a time, as a <track> element. The WebVTT is in the time of
// the file; its cues are moved to the element's clock, plus the viewer's delay.
// An ASS/SSA subtitle is drawn with its styles instead where the browser can
// (styled-subtitles.js), and falls back to the WebVTT track when that fails.

import { subtitleRenderer } from './styled-subtitles.js';

const CONVERSION_TIMEOUT_MS = 900_000;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

export class Subtitles {
    delayMs = 0;

    #video;
    #element = null;
    #address = null;
    #shift = 0;
    #request = 0;
    #texts = new Map();
    #times = new WeakMap();
    #styled;
    #context;
    #track = null;
    #report = () => {};

    /**
     * @param {HTMLVideoElement} video
     * @param {{styled?: ?import('./styled-subtitles.js').StyledRenderer,
     *   context?: () => {enabled: boolean, supported: boolean, casting: boolean, pictureInPicture: boolean}}} options
     */
    constructor(video, { styled = null, context = () => ({ enabled: false, supported: false, casting: false, pictureInPicture: false }) } = {}) {
        this.#video = video;
        this.#styled = styled;
        this.#context = context;
    }

    /** Whether the subtitle on screen is drawn with its styles. */
    get styled() {
        return this.#styled?.active ?? false;
    }

    /**
     * @param {{id: number, url: string, language: ?string}|null} track
     * @param {number} shift seconds, see Playback.cueShift
     * @param {(state: 'preparing'|'shown'|'failed') => void} report
     */
    async show(track, shift, report) {
        const request = ++this.#request;
        this.#shift = shift;
        this.#track = track;
        this.#report = report;
        this.#remove();

        if (!track) {
            return;
        }

        if (this.#styled && subtitleRenderer(track, this.#context()) === 'styled') {
            const drawn = await this.#showStyled(track, request, report);

            if (drawn !== false) {
                return;
            }
        }

        try {
            let text = this.#texts.get(track.id);

            if (text === undefined) {
                report('preparing');
                text = await this.#download(track.url, request);

                if (text === null) {
                    return;
                }

                this.#texts.set(track.id, text);
            }

            this.#add(track, text);
            report('shown');
        } catch {
            if (request === this.#request) {
                report('failed');
            }
        }
    }

    /** Abandons whatever is loading, for example when the source goes away. */
    clear() {
        this.#request++;
        this.#track = null;
        this.#remove();
    }

    /** Shows an ASS/SSA subtitle again, after something that decides how changed. */
    refresh() {
        if (this.#track?.styled_url) {
            this.show(this.#track, this.#shift, this.#report);
        }
    }

    delayBy(milliseconds) {
        this.delayMs += milliseconds;
        this.#place();
    }

    /**
     * Resolves to true when drawn, null when replaced meanwhile, false when the
     * WebVTT track has to stand in.
     */
    async #showStyled(track, request, report) {
        const key = `styled:${track.id}`;

        try {
            let text = this.#texts.get(key);

            if (text === undefined) {
                report('preparing');
                text = await this.#download(track.styled_url, request);

                if (text === null) {
                    return null;
                }

                this.#texts.set(key, text);
            }

            if (request !== this.#request) {
                return null;
            }

            if (!await this.#styled.start(text, -this.#offset())) {
                return null;
            }

            if (request !== this.#request) {
                return null;
            }

            report('shown');

            return true;
        } catch (error) {
            if (request !== this.#request) {
                return null;
            }

            // WebAssembly, the worker or the script failed: the plain text is better than nothing.
            console.warn('Styled subtitles are not available, showing plain text.', error);
            this.#styled.destroy();

            return false;
        }
    }

    /** Seconds from file time to the element's clock, the viewer's delay included. */
    #offset() {
        return this.#shift + this.delayMs / 1000;
    }

    // A worker converts on first use, which can take minutes for text inside a large file.
    async #download(url, request) {
        const deadline = Date.now() + CONVERSION_TIMEOUT_MS;

        while (Date.now() < deadline) {
            const response = await fetch(url, { cache: 'no-store' });

            if (request !== this.#request) {
                return null;
            }

            if (response.ok) {
                const text = await response.text();

                return request === this.#request ? text : null;
            }

            if (response.status !== 503) {
                break;
            }

            await sleep(1000 * (Number(response.headers.get('Retry-After')) || 1));

            if (request !== this.#request) {
                return null;
            }
        }

        throw new Error('subtitle');
    }

    #add(track, text) {
        const element = document.createElement('track');
        element.kind = 'subtitles';
        element.srclang = track.language || 'und';
        this.#address = URL.createObjectURL(new Blob([text], { type: 'text/vtt' }));
        element.src = this.#address;
        element.addEventListener('load', () => this.#place());
        this.#video.append(element);
        element.track.mode = 'showing';
        this.#element = element;
    }

    #place() {
        const shift = this.#offset();

        if (this.#styled?.active) {
            this.#styled.offset = -shift;
        }

        for (const cue of this.#element?.track.cues ?? []) {
            if (!this.#times.has(cue)) {
                this.#times.set(cue, [cue.startTime, cue.endTime]);
            }

            const [start, end] = this.#times.get(cue);
            cue.startTime = Math.max(0, start + shift);
            cue.endTime = Math.max(0, end + shift);
        }
    }

    #remove() {
        this.#styled?.destroy();

        if (this.#element) {
            this.#element.track.mode = 'disabled';
            this.#element.remove();
            this.#element = null;
            URL.revokeObjectURL(this.#address);
        }
    }
}
