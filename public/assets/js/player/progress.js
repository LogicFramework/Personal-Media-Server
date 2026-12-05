// Position reports to the server (docs/API.md, Progress reports). The grant
// token in the stream address is the credential: no cookie and no CSRF token.

const TIMEOUT_MS = 15_000;

export const progressUrl = (streamUrl) => streamUrl.replace(/\/(?:file|hls\/[^/]*)$/, '/progress');

const payload = (positionMs, state) => ({ position_ms: Math.max(0, Math.round(positionMs)), state });

export class ProgressReporter {
    #request;
    #waiting = [];
    #sending = false;
    #released = new Set();

    constructor(request = (url, options) => fetch(url, options)) {
        this.#request = request;
    }

    /**
     * Sends one at a time, so that reports arrive in the order of the playback.
     *
     * @param {string} streamUrl the session's media address
     * @param {number} positionMs in the time of the file
     * @param {'playing'|'paused'|'ended'} state
     */
    report(streamUrl, positionMs, state) {
        const url = progressUrl(streamUrl);

        if (this.#released.has(url)) {
            return;
        }

        // A newer position replaces one still waiting; reaching the end is never dropped.
        this.#waiting = this.#waiting.filter((r) => r.url !== url || r.body.state === 'ended');
        this.#waiting.push({ url, body: payload(positionMs, state) });
        this.#drain();
    }

    /**
     * The last report of a session, which also ends it. Sent at once, because the
     * page may be going away; keepalive lets it finish after that.
     *
     * @returns {Promise<boolean>} whether the server took it and ended the session
     */
    release(streamUrl, positionMs, state) {
        const url = progressUrl(streamUrl);
        this.#released.add(url);
        this.#waiting = this.#waiting.filter((r) => r.url !== url);

        return this.#send(url, { ...payload(positionMs, state), release: true })
            .then((response) => response.ok, () => false);
    }

    async #drain() {
        if (this.#sending) {
            return;
        }

        this.#sending = true;

        while (this.#waiting.length) {
            const { url, body } = this.#waiting.shift();

            try {
                // A refused report is not repeated: the next one is at most 10 s away,
                // and the player notices an ended grant by itself.
                await this.#send(url, body);
            } catch {
                // The network failed: likewise.
            }
        }

        this.#sending = false;
    }

    async #send(url, body) {
        return this.#request(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            credentials: 'omit',
            keepalive: true,
            signal: AbortSignal.timeout(TIMEOUT_MS),
        });
    }
}
