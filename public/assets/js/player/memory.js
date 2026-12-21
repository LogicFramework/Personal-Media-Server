// What the player remembers in this browser: the volume, the delay a viewer
// set for a subtitle, and whether ASS/SSA subtitles are drawn with their styles. Without storage it still holds for the life of the page.

const VOLUME_KEY = 'pms_volume';
const DELAY_KEY = 'pms_subtitle_delays';
const STYLED_KEY = 'pms_styled_subtitles';

/** Subtitles whose delay is kept; the one set longest ago goes first. */
export const DELAYS_KEPT = 200;

/** @param {'localStorage'|'sessionStorage'} kind of the browser, or of the tab */
export function browserStorage(kind = 'localStorage') {
    try {
        return window[kind];
    } catch {
        return null;
    }
}

/** A track named by the page ("" for none) as a number or null. */
export const trackId = (value) => (value ? Number(value) : value === '0' ? 0 : null);

export class PlayerMemory {
    #storage;
    #delays;

    constructor(storage) {
        this.#storage = storage;
        const kept = this.#read(DELAY_KEY);
        this.#delays = new Map(Array.isArray(kept) ? kept.filter((entry) => Array.isArray(entry)) : []);
    }

    /** @returns {?{volume: number, muted: boolean}} */
    volume() {
        const kept = this.#read(VOLUME_KEY);
        const volume = kept?.volume;

        return typeof volume === 'number' && volume >= 0 && volume <= 1
            ? { volume, muted: kept.muted === true }
            : null;
    }

    saveVolume(volume, muted) {
        this.#write(VOLUME_KEY, { volume, muted });
    }

    /** Styled ASS/SSA subtitles: on unless turned off in this browser. */
    styledSubtitles() {
        return this.#read(STYLED_KEY) !== false;
    }

    saveStyledSubtitles(on) {
        this.#write(STYLED_KEY, on === true);
    }

    /** Milliseconds; 0 when none was set. */
    delay(subtitleId) {
        return Number(this.#delays.get(subtitleId)) || 0;
    }

    saveDelay(subtitleId, milliseconds) {
        this.#delays.delete(subtitleId);

        if (milliseconds !== 0) {
            this.#delays.set(subtitleId, milliseconds);
        }

        while (this.#delays.size > DELAYS_KEPT) {
            this.#delays.delete(this.#delays.keys().next().value);
        }

        this.#write(DELAY_KEY, [...this.#delays]);
    }

    #read(key) {
        try {
            return JSON.parse(this.#storage?.getItem(key) ?? 'null');
        } catch {
            return null;
        }
    }

    #write(key, value) {
        try {
            this.#storage?.setItem(key, JSON.stringify(value));
        } catch {
            // Full or refused: only the next page forgets.
        }
    }
}
