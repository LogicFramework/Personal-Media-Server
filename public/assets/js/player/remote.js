// The phone as a remote: an open player says every two seconds what it plays and where it is,
// and does what a phone of the same account asked meanwhile (docs/API.md, Remote).

import { closeRemote, registerRemote, reportRemote } from './api.js';

/** How often the player tells the server where it is and takes its commands. */
export const POLL_MS = 2000;

/**
 * What a command means for this player now, or null when there is nothing to do.
 *
 * @param {{command: string, value: ?number}} command
 * @param {{playing: boolean, position_ms: number, duration_ms: ?number, marker: ?string, has_next: boolean,
 *          audio: {index: number, selected: boolean}[], subtitles: {id: number, selected: boolean}[]}} state
 * @returns {{type: 'play'}|{type: 'pause'}|{type: 'seek', ms: number}|{type: 'skipMarker'}|{type: 'next'}
 *          |{type: 'audio', index: number}|{type: 'subtitle', id: ?number}|null}
 */
export function planCommand({ command, value }, state) {
    const end = state.duration_ms > 0 ? state.duration_ms : Infinity;
    const place = (ms) => Math.round(Math.min(end, Math.max(0, ms)));

    switch (command) {
        case 'play':
            return state.playing ? null : { type: 'play' };
        case 'pause':
            return state.playing ? { type: 'pause' } : null;
        case 'seek':
            return Number.isInteger(value) ? { type: 'seek', ms: place(value) } : null;
        case 'skip':
            return Number.isInteger(value) && value !== 0 ? { type: 'seek', ms: place(state.position_ms + value * 1000) } : null;
        case 'skip_marker':
            return state.marker ? { type: 'skipMarker' } : null;
        case 'next':
            return state.has_next ? { type: 'next' } : null;
        case 'audio': {
            const track = state.audio.find((t) => t.index === value);

            return track && !track.selected ? { type: 'audio', index: value } : null;
        }
        case 'subtitle': {
            const current = state.subtitles.find((t) => t.selected)?.id ?? 0;

            if (value === current || (value !== 0 && !state.subtitles.some((t) => t.id === value))) {
                return null;
            }

            return { type: 'subtitle', id: value === 0 ? null : value };
        }
        default:
            return null;
    }
}

/**
 * Registers the player and keeps telling the server about it.
 *
 * @param {{fileId: number, state: () => object, apply: (plan: object) => Promise<void>|void}} player
 */
export function initRemoteControl(player) {
    // No remote control in the public demo: visitors share one account.
    if (document.body.dataset.demo !== undefined) {
        return;
    }

    let id = null;
    let stopped = false;

    async function register() {
        id = (await registerRemote(player.fileId, player.state())).id;
    }

    async function tick() {
        if (stopped) {
            return;
        }

        try {
            if (id === null) {
                await register();
            } else {
                const { commands } = await reportRemote(id, player.state());

                for (const command of commands) {
                    const plan = planCommand(command, player.state());

                    if (plan) {
                        await player.apply(plan);
                    }
                }
            }
        } catch (error) {
            // The server forgot the player (a long sleep): it registers again.
            if (error?.status === 404) {
                id = null;
            }
        }

        setTimeout(tick, document.hidden ? POLL_MS * 5 : POLL_MS);
    }

    window.addEventListener('pagehide', () => {
        stopped = true;

        if (id !== null) {
            closeRemote(id);
        }
    });

    tick();
}
