// ASS/SSA subtitles drawn with their fonts, colours and positions by JASSUB
// (libass in WebAssembly, public/assets/vendor/jassub/NOTICE.md), on a canvas over
// the video. Loaded only when such a subtitle is shown, like hls.js. Everything
// else, and every browser that cannot, gets the WebVTT text track (subtitles.js).

export const JASSUB_URL = '/assets/vendor/jassub/dist/jassub.js';

/**
 * Whether this browser can run JASSUB: WebAssembly, a module worker drawing on an
 * OffscreenCanvas, and requestVideoFrameCallback, whose polyfill is not shipped.
 */
export function styledSupported(env = globalThis) {
    try {
        return typeof env.WebAssembly?.instantiate === 'function'
            && typeof env.Worker === 'function'
            && typeof env.OffscreenCanvas === 'function'
            && typeof env.ResizeObserver === 'function'
            && typeof env.HTMLCanvasElement?.prototype.transferControlToOffscreen === 'function'
            && typeof env.HTMLVideoElement?.prototype.requestVideoFrameCallback === 'function';
    } catch {
        return false;
    }
}

/**
 * How a subtitle is shown: 'styled' by JASSUB, 'text' as a WebVTT track, or null for none.
 * A television gets WebVTT (Cast receivers do not run JASSUB), and so does the
 * picture-in-picture window, which shows the video element without the canvas.
 *
 * @param {?{styled_url?: ?string}} track
 * @param {{enabled: boolean, supported: boolean, casting: boolean, pictureInPicture: boolean}} context
 */
export function subtitleRenderer(track, { enabled, supported, casting, pictureInPicture }) {
    if (!track) {
        return null;
    }

    return track.styled_url && enabled && supported && !casting && !pictureInPicture ? 'styled' : 'text';
}

let library;

/** The JASSUB class, imported once and only when asked for. */
export function loadJassub(url = JASSUB_URL) {
    library ??= import(url).then((module) => module.default).catch((error) => {
        library = undefined;
        throw error;
    });

    return library;
}

export class StyledRenderer {
    #video;
    #load;
    #instance = null;

    /**
     * @param {HTMLVideoElement} video
     * @param {() => Promise<any>} load resolves to the JASSUB class
     */
    constructor(video, load = () => loadJassub()) {
        this.#video = video;
        this.#load = load;
    }

    get active() {
        return this.#instance !== null;
    }

    /**
     * Draws an ASS script over the video. Rejects when JASSUB cannot run here; resolves
     * to false when another start or destroy() came first, true when it is drawing.
     *
     * @param {string} content the ASS text, in file time
     * @param {number} timeOffset seconds added to the element's time to get file time
     */
    async start(content, timeOffset) {
        this.destroy();
        const owner = Symbol('start');
        this.#instance = owner;
        const JASSUB = await this.#load();

        if (this.#instance !== owner) {
            return false;
        }

        const instance = new JASSUB({
            video: this.#video,
            subContent: content,
            timeOffset,
            // No Local Font Access permission prompt, no Google Fonts: the default font
            // stands in for every font the script names.
            queryFonts: false,
        });
        this.#instance = instance;

        try {
            await instance.ready;
        } catch (error) {
            if (this.#instance === instance) {
                this.destroy();
            } else {
                instance.destroy().catch(() => {});
            }

            throw error;
        }

        return this.#instance === instance;
    }

    /** Seconds added to the element's time; drawn again at once, also while paused. */
    set offset(seconds) {
        const instance = this.#instance;

        if (instance && typeof instance !== 'symbol' && instance.timeOffset !== seconds) {
            instance.timeOffset = seconds;
            instance.resize?.(true).catch(() => {});
        }
    }

    /** Removes the canvas and ends the worker. */
    destroy() {
        const instance = this.#instance;
        this.#instance = null;

        if (instance && typeof instance !== 'symbol') {
            instance.destroy().catch(() => {});
        }
    }
}
