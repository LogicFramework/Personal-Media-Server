// What comes after a file (ACT-05): the following part of the same title, or the
// next episode as /api/v1/titles/{id}/next names it. With the profile's
// autoplay it starts after a countdown; after a few such starts in a row the
// viewer is asked first.

export const COUNTDOWN_S = 10;
export const AUTOMATIC_LIMIT = 3;
const KEY = 'pms_automatic_starts';

export function episodeName(title, strings) {
    const code = title.episode_number === null
        ? null
        : strings.episodeCode.replace('{season}', title.season_number).replace('{episode}', title.episode_number);

    return [title.show?.name, code, title.name].filter(Boolean).join(' · ');
}

/**
 * @returns {Promise<?{kind: 'part'|'episode', fileId: number, title: ?object, autoplay: boolean}>}
 */
export async function findNext({ titleId, fileId, nextPartFileId }, request = (url, options) => fetch(url, options)) {
    if (!titleId) {
        return null;
    }

    let answer = null;

    try {
        const response = await request(`/api/v1/titles/${titleId}/next?media_file_id=${fileId}`, {
            headers: { Accept: 'application/json' },
        });
        answer = response.ok ? await response.json() : null;
    } catch {
        // No offer is better than a wrong one.
    }

    // A title split into files goes on in its next part, before any other episode.
    if (nextPartFileId) {
        return { kind: 'part', fileId: nextPartFileId, title: null, autoplay: answer?.autoplay === true };
    }

    return answer?.data?.media_file_id
        ? { kind: 'episode', fileId: answer.data.media_file_id, title: answer.data.title, autoplay: answer.autoplay === true }
        : null;
}

/** How many files in a row started without anyone doing anything; kept for the tab. */
export class AutomaticStarts {
    #storage;

    constructor(storage) {
        this.#storage = storage;
    }

    get count() {
        return Number(this.#storage?.getItem(KEY)) || 0;
    }

    add() {
        this.#storage?.setItem(KEY, String(this.count + 1));
    }

    reset() {
        this.#storage?.removeItem(KEY);
    }
}

export class Countdown {
    #timer = null;
    #timers;

    constructor(timers = { every: (fn, ms) => setInterval(fn, ms), stop: (id) => clearInterval(id) }) {
        this.#timers = timers;
    }

    /** Calls tick with the seconds left, at once and every second, then done. */
    start(seconds, tick, done) {
        this.stop();
        let left = seconds;
        tick(left);
        this.#timer = this.#timers.every(() => {
            left -= 1;

            if (left > 0) {
                tick(left);
            } else {
                this.stop();
                done();
            }
        }, 1000);
    }

    stop() {
        if (this.#timer !== null) {
            this.#timers.stop(this.#timer);
            this.#timer = null;
        }
    }
}

/** 'manual' waits for a click, 'ask' also asks whether anyone is there, 'countdown' starts by itself. */
export function offerMode(offer, automaticStarts) {
    if (!offer.autoplay) {
        return 'manual';
    }

    return automaticStarts >= AUTOMATIC_LIMIT ? 'ask' : 'countdown';
}

function tabStorage() {
    try {
        return window.sessionStorage;
    } catch {
        return null;
    }
}

export function initNext(root, { titleId, fileId, nextPartFileId, strings, beforeGo = () => {} }) {
    const find = (name) => root.querySelector(`[data-${name}]`);
    const card = find('next');
    const starts = new AutomaticStarts(tabStorage());
    const countdown = new Countdown();
    let current = null;
    let request = 0;

    const go = (offer) => {
        beforeGo(offer);
        window.location.replace(`/play/${offer.fileId}`);
    };
    const lookUp = () => findNext({ titleId, fileId, nextPartFileId });

    function dismiss() {
        request++;
        countdown.stop();
        current = null;
        card.hidden = true;
    }

    function show(offer) {
        current = offer;
        const mode = offerMode(offer, starts.count);
        const heading = offer.kind === 'part' ? strings.nextPart : strings.nextEpisode;
        find('next-heading').textContent = mode === 'ask' ? `${strings.stillWatching} ${heading}` : heading;
        find('next-name').textContent = offer.title ? episodeName(offer.title, strings) : '';
        find('next-countdown').textContent = '';
        card.hidden = false;

        if (mode === 'countdown') {
            countdown.start(
                COUNTDOWN_S,
                (left) => {
                    find('next-countdown').textContent = strings.nextIn.replace('{value}', String(left));
                },
                () => {
                    starts.add();
                    go(offer);
                },
            );
        }
    }

    // Anything the viewer does shows that someone is there.
    for (const type of ['click', 'keydown']) {
        document.addEventListener(type, () => starts.reset(), { capture: true });
    }

    find('next-play').addEventListener('click', () => current && go(current));
    find('next-cancel').addEventListener('click', () => {
        dismiss();
        root.dispatchEvent(new CustomEvent('pms:next-cancelled'));
    });

    return {
        get visible() {
            return current !== null;
        },
        /** The file has ended. */
        async offer() {
            dismiss();
            const mine = request;
            const offer = await lookUp();

            if (offer && mine === request) {
                show(offer);
            }
        },
        dismiss,
        /** The viewer asks for it, at any moment. */
        async playNext() {
            const offer = current ?? await lookUp();

            if (offer) {
                starts.reset();
                go(offer);
            }
        },
    };
}
