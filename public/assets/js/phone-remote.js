// /remote: the phone controls a player of the same account. It asks every two seconds what the
// account plays and sends what is pressed (docs/API.md, Remote).

import { remoteCommand, remotePlayers } from './player/api.js';

export const POLL_MS = 2000;

/** A player not heard from for this long is said not to answer (the server drops it at 15 s). */
export const QUIET_MS = 6000;

/**
 * Where a player is now, from what it said and how long ago.
 *
 * @param {{playing: boolean, position_ms: number, duration_ms: ?number, seen_ms_ago: number}} player
 * @param {number} sinceMs milliseconds since the answer arrived
 * @returns {number}
 */
export function estimatePosition(player, sinceMs) {
    const moved = player.playing ? Math.max(0, player.seen_ms_ago + sinceMs) : 0;
    const position = player.position_ms + moved;

    return player.duration_ms > 0 ? Math.min(player.duration_ms, position) : position;
}

/**
 * Which player to show: the one chosen while it is there, otherwise the only one, otherwise none.
 *
 * @param {{id: string}[]} players
 * @param {?string} chosen
 * @returns {?string}
 */
export function pick(players, chosen) {
    if (chosen !== null && players.some((p) => p.id === chosen)) {
        return chosen;
    }

    return players.length === 1 ? players[0].id : null;
}

/** "1:02:03" or "2:03". */
export function clock(ms) {
    const total = Math.max(0, Math.floor(ms / 1000));
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');

    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

export function initPhoneRemote() {
    const root = document.querySelector('[data-phone-remote]');

    if (!root) {
        return;
    }

    const strings = JSON.parse(root.dataset.strings);
    const find = (name) => root.querySelector(`[data-${name}]`);
    const list = find('players');
    const panel = find('panel');
    const empty = find('empty');
    const note = find('note');
    const timeline = find('timeline');
    let players = [];
    let chosen = null;
    let arrived = 0;
    let lost = false;
    let dragging = false;

    const current = () => players.find((p) => p.id === chosen) ?? null;
    const say = (text) => {
        note.textContent = text;
        note.hidden = text === '';
    };

    function option(value, label, selected) {
        const element = document.createElement('option');
        element.value = String(value);
        element.textContent = label;
        element.selected = selected;

        return element;
    }

    function renderList() {
        list.replaceChildren(...players.map((player) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = `list-group-item list-group-item-action${player.id === chosen ? ' active' : ''}`;
            button.textContent = player.title || '—';
            button.dataset.player = player.id;
            button.setAttribute('aria-pressed', player.id === chosen ? 'true' : 'false');

            return button;
        }));
        list.hidden = players.length < 2;
        empty.hidden = players.length > 0 || lost;
    }

    function renderPanel() {
        const player = current();
        panel.hidden = player === null;

        if (!player) {
            return;
        }

        const position = estimatePosition(player, Date.now() - arrived);
        const quiet = player.seen_ms_ago + (Date.now() - arrived) > QUIET_MS;
        find('title').textContent = player.title;
        find('state').textContent = quiet ? strings.lost : '';
        find('state').hidden = !quiet;
        panel.classList.toggle('pms-remote-quiet', quiet);

        const toggle = find('toggle');
        toggle.dataset.command = player.playing ? 'pause' : 'play';
        toggle.querySelector('[data-when="play"]').hidden = player.playing;
        toggle.querySelector('[data-when="pause"]').hidden = !player.playing;
        toggle.setAttribute('aria-label', player.playing ? strings.pause : strings.play);

        if (!dragging) {
            timeline.max = String(Math.round((player.duration_ms ?? 0) / 1000));
            timeline.value = String(Math.round(position / 1000));
        }

        const shown = dragging ? Number(timeline.value) * 1000 : position;
        find('time').textContent = `${clock(shown)} / ${clock(player.duration_ms ?? 0)}`;
        timeline.setAttribute('aria-valuetext', find('time').textContent);
        timeline.disabled = !(player.duration_ms > 0);

        const marker = find('marker');
        marker.hidden = player.marker === null;
        marker.textContent = player.marker === 'credits' ? strings.skipCredits : strings.skipIntro;
        find('next').hidden = !player.has_next;

        const audio = find('audio');
        audio.replaceChildren(...player.audio.map((t) => option(t.index, t.label, t.selected)));
        audio.closest('[data-choice]').hidden = player.audio.length < 2;

        const subtitles = find('subtitles');
        const on = player.subtitles.some((t) => t.selected);
        subtitles.replaceChildren(option(0, strings.subtitlesOff, !on), ...player.subtitles.map((t) => option(t.id, t.label, t.selected)));
        subtitles.closest('[data-choice]').hidden = player.subtitles.length === 0;
    }

    function render() {
        renderList();
        renderPanel();
    }

    async function poll() {
        try {
            const { data } = await remotePlayers();
            const had = chosen;
            players = data;
            arrived = Date.now();
            chosen = pick(players, chosen);
            // The player that was being controlled went away.
            lost = had !== null && chosen === null;
            say(lost ? strings.lost : '');
        } catch {
            say(strings.failed);
        }

        render();
        setTimeout(poll, POLL_MS);
    }

    async function send(command, value) {
        const player = current();

        if (!player) {
            return;
        }

        try {
            await remoteCommand(player.id, command, value);
        } catch (error) {
            say(error?.status === 404 ? strings.lost : strings.failed);
        }
    }

    root.addEventListener('click', (event) => {
        const pick = event.target.closest('[data-player]');

        if (pick) {
            chosen = pick.dataset.player;
            lost = false;
            render();

            return;
        }

        const button = event.target.closest('[data-command]');

        if (button) {
            const value = button.dataset.value === undefined ? undefined : Number(button.dataset.value);
            send(button.dataset.command, value);

            // What was pressed shows at once; the next answer confirms it.
            const player = current();

            if (player && (button.dataset.command === 'play' || button.dataset.command === 'pause')) {
                player.playing = button.dataset.command === 'play';
                renderPanel();
            }
        }
    });

    timeline.addEventListener('input', () => {
        dragging = true;
        renderPanel();
    });
    timeline.addEventListener('change', () => {
        dragging = false;
        send('seek', Number(timeline.value) * 1000);
    });
    find('audio').addEventListener('change', (event) => send('audio', Number(event.target.value)));
    find('subtitles').addEventListener('change', (event) => send('subtitle', Number(event.target.value)));

    // The time moves between answers.
    setInterval(renderPanel, 1000);
    poll();
}
