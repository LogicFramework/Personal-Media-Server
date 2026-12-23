// Watching together: everyone in a party is kept at the same place. The page asks the server where
// the party is every two seconds and follows; what this viewer does (play, pause, move) is told to
// the server, and the others follow in turn. Each viewer has their own stream.

import { changeParty, createParty, leaveParty, partyState } from './api.js';

/** How often the party is asked about. */
export const POLL_MS = 2000;

/** A viewer this far from the party is moved to it. */
export const DRIFT_MS = 2500;

/**
 * What this viewer must do to be where the party is.
 *
 * @param {{playing: boolean, position_ms: number, changed_at_ms: number}} party
 * @param {{playing: boolean, positionMs: number}} local
 * @param {number} serverNowMs the server's clock now
 * @returns {{seekMs: ?number, play: ?boolean}} a place to move to, and whether to start (true) or pause (false)
 */
export function follow(party, local, serverNowMs) {
    const expected = party.position_ms + (party.playing ? Math.max(0, serverNowMs - party.changed_at_ms) : 0);

    return {
        seekMs: Math.abs(expected - local.positionMs) > DRIFT_MS ? expected : null,
        play: party.playing === local.playing ? null : party.playing,
    };
}

/** "Ana, Bob" of the members other than this viewer. */
export function others(members) {
    return members.filter((m) => !m.you).map((m) => m.name).join(', ');
}

/**
 * @param {HTMLElement} root the player
 * @param {{video: HTMLVideoElement, fileId: number, strings: object, position: () => number, seekTo: (ms: number) => Promise<void>}} player
 */
export function initParty(root, player) {
    // No watch parties in the public demo.
    if (document.body.dataset.demo !== undefined) {
        return;
    }

    const panel = root.querySelector('[data-party-panel]');
    const note = root.querySelector('[data-party-note]');
    const strings = player.strings.party;
    const say = (text) => {
        note.textContent = text;
        note.hidden = text === '';
    };

    root.querySelector('[data-party-start]')?.addEventListener('click', async () => {
        try {
            const created = await createParty(player.fileId, player.position());
            location.assign(`/play/${player.fileId}?party=${encodeURIComponent(created.code)}`);
        } catch {
            say(strings.failed);
        }
    });

    const code = root.dataset.party;

    if (!code || !panel) {
        return;
    }

    const { video } = player;
    const members = root.querySelector('[data-party-members]');
    let clockOffset = 0;
    let revision = -1;
    // Set while this page follows the party, so that what it does is not told back.
    let following = 0;
    let stopped = false;

    const local = () => ({ playing: !video.paused && !video.ended, positionMs: player.position() });

    async function apply(state) {
        revision = state.revision;
        const todo = follow(state, local(), Date.now() + clockOffset);
        following++;

        try {
            if (todo.seekMs !== null) {
                await player.seekTo(todo.seekMs);
            }

            if (todo.play === true) {
                await video.play().catch(() => {});
            } else if (todo.play === false) {
                video.pause();
            }
        } finally {
            // The media events of what was just done arrive after this.
            setTimeout(() => { following--; }, 600);
        }
    }

    async function poll() {
        if (stopped) {
            return;
        }

        try {
            const sent = Date.now();
            const state = await partyState(code);
            clockOffset = state.now_ms - (sent + Date.now()) / 2;
            const names = others(state.members);
            members.textContent = names === '' ? strings.alone : strings.with.replace('{names}', names);
            say('');

            if (state.revision !== revision) {
                await apply(state);
            }
        } catch (error) {
            if (error?.status === 404) {
                stopped = true;
                say(strings.ended);

                return;
            }

            say(strings.failed);
        }

        setTimeout(poll, POLL_MS);
    }

    async function tell() {
        // Nothing is told before the page has followed the party once: opening is not a change.
        if (following > 0 || stopped || revision < 0) {
            return;
        }

        try {
            const state = await changeParty(code, local().playing, local().positionMs);
            revision = state.revision;
        } catch {
            say(strings.failed);
        }
    }

    video.addEventListener('play', tell);
    video.addEventListener('pause', () => {
        if (!video.ended) {
            tell();
        }
    });
    video.addEventListener('seeked', tell);

    root.querySelector('[data-party-copy]')?.addEventListener('click', async (event) => {
        const url = new URL(event.currentTarget.dataset.url, location.href).href;

        try {
            await navigator.clipboard.writeText(url);
            say(strings.copied);
        } catch {
            say(url);
        }
    });

    root.querySelector('[data-party-leave]')?.addEventListener('click', async () => {
        stopped = true;
        await leaveParty(code);
        location.assign(`/play/${player.fileId}`);
    });

    poll();
}
