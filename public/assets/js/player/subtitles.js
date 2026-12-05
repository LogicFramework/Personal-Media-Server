// One text subtitle at a time, as a <track> element. The WebVTT is in the time of
// the file; its cues are moved to the element's clock, plus the viewer's delay.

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

    constructor(video) {
        this.#video = video;
    }

    /**
     * @param {{id: number, url: string, language: ?string}|null} track
     * @param {number} shift seconds, see Playback.cueShift
     * @param {(state: 'preparing'|'shown'|'failed') => void} report
     */
    async show(track, shift, report) {
        const request = ++this.#request;
        this.#shift = shift;
        this.#remove();

        if (!track) {
            return;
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
        this.#remove();
    }

    delayBy(milliseconds) {
        this.delayMs += milliseconds;
        this.#place();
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
        const shift = this.#shift + this.delayMs / 1000;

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
        if (this.#element) {
            this.#element.track.mode = 'disabled';
            this.#element.remove();
            this.#element = null;
            URL.revokeObjectURL(this.#address);
        }
    }
}
