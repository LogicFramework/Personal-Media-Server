// The Cast button and the remote view of the player page (docs/UI-UX.md,
// Casting). Loaded, together with Google's script, only when the page says that
// casting is switched on and a television can reach the server.

import * as api from './api.js';
import { CastController } from './cast.js';
import { continueOnTv } from './cast-media.js';
import { audioLabel, clock, subtitleLabel } from './labels.js';
import { browserStorage } from './memory.js';
import { ProgressReporter } from './progress.js';

/**
 * @param {Element} root the player
 * @param {object} player what the local player offers
 * @param {() => {positionMs, audioIndex, subtitleId}} player.current
 * @param {() => Promise<unknown>} player.handOff
 * @param {(positionMs: number, tracks: object) => void} player.resume
 * @param {() => void} player.finished
 * @param {(text: string, options: object) => void} player.status
 */
export function initCast(root, player, { strings, locale, fileId, resumeWanted }) {
    const find = (name) => root.querySelector(`[data-cast-${name}]`);
    const text = strings.cast;
    const note = find('note');
    const load = find('load');
    const panel = find('controls');
    const local = root.querySelector('.pms-controls:not([data-cast-controls])');
    const timeline = find('timeline');
    const audioMenu = find('audio');
    const subtitleMenu = find('subtitles');
    const handle = { active: false, connected: false, playPause() {}, skip() {}, volume() {}, mute() {}, leaving() {}, next() {} };
    let controller = null;
    let scrubbing = false;
    let shown = false;
    let menusOf = null;
    let lastTracks = {};
    // What went wrong last; kept until something new is sent to the television.
    let problem = '';

    function say(message) {
        note.textContent = message;
        note.hidden = message === '';
    }

    // The framework needs a secure page; http://localhost counts as one.
    if (!window.isSecureContext) {
        say(text.insecure.replace('{address}', root.dataset.castBase));

        return handle;
    }

    const deviceName = () => controller.deviceName || text.device;

    function toggleIcon(button, on) {
        button.querySelector('[data-when="off"]').hidden = on;
        button.querySelector('[data-when="on"]').hidden = !on;
        button.setAttribute('aria-label', on ? button.dataset.labelOn : button.dataset.labelOff);
        button.title = button.getAttribute('aria-label');
    }

    // Rebuilt only when the television gets another session: an open menu stays open.
    function renderMenus(media) {
        if (menusOf !== media) {
            menusOf = media;
            audioMenu.replaceChildren(...(media.audio.length
                ? media.audio.map((track, i) => new Option(audioLabel(track, i, strings, locale), String(track.index)))
                : [new Option(strings.noAudio, '')]));
            subtitleMenu.replaceChildren(
                new Option(media.subtitles.length ? strings.subtitlesOff : strings.noSubtitles, ''),
                ...media.subtitles.map((track, i) => new Option(subtitleLabel(track, i, strings, locale), String(track.id))),
            );
        }

        audioMenu.value = media.audioIndex === null ? '' : String(media.audioIndex);
        subtitleMenu.value = media.subtitleId === null ? '' : String(media.subtitleId);
        audioMenu.disabled = media.audio.length < 2 || controller.busy !== null;
        subtitleMenu.disabled = media.subtitles.length === 0 || controller.busy !== null;
    }

    function render() {
        const { active, media, busy } = controller;
        handle.connected = controller.connected;
        handle.active = active;
        panel.hidden = !active;
        local.hidden = active;
        load.hidden = !controller.connected || active;

        if (busy !== null) {
            problem = '';
        }

        if (!active) {
            if (shown) {
                shown = false;
                player.status('', { cover: false });
            }

            say(problem || (controller.connected ? text.otherPage.replace('{device}', deviceName()) : ''));

            return;
        }

        shown = true;
        const message = busy === 'seeking' ? text.seeking : busy ? text.starting : text.playing;
        player.status(message.replace('{device}', deviceName()), { busy: busy !== null, cover: true });
        say(problem);

        const duration = controller.durationMs;
        const position = scrubbing ? Number(timeline.value) * 1000 : controller.positionMs;
        timeline.max = String(Math.round(duration / 1000));

        if (!scrubbing) {
            timeline.value = String(Math.round(position / 1000));
        }

        find('time').textContent = `${clock(position)} / ${clock(duration)}`;
        timeline.setAttribute('aria-valuetext', `${clock(position)} / ${clock(duration)}`);
        toggleIcon(find('play'), !controller.paused);
        toggleIcon(find('mute'), controller.muted || controller.volume === 0);
        find('volume').value = String(controller.muted ? 0 : controller.volume);

        for (const control of panel.querySelectorAll('button, input')) {
            control.disabled = busy !== null && !control.matches('[data-cast-stop], [data-cast-mute], [data-cast-volume]');
        }

        if (media) {
            lastTracks = { audioIndex: media.audioIndex, subtitleId: media.subtitleId };
            renderMenus(media);
        }
    }

    function start() {
        controller = new CastController({
            framework: window.cast.framework,
            chromeCast: window.chrome.cast,
            api,
            reporter: new ProgressReporter(),
            fileId,
            current: player.current,
            handOff: player.handOff,
            trackName: (track, index) => subtitleLabel(track, index, strings, locale),
            resumeWanted,
        });
        controller.addEventListener('change', render);
        controller.addEventListener('notice', ({ detail }) => {
            problem = detail.message || text[detail.code] || strings.errors[detail.code] || text.loadFailed;
            say(problem);
        });
        controller.addEventListener('released', ({ detail }) => player.resume(detail.positionMs, lastTracks));
        controller.addEventListener('finished', () => player.finished());

        Object.assign(handle, {
            playPause: () => controller.playPause(),
            skip: (seconds) => controller.skip(seconds),
            volume: (change) => controller.setVolume(controller.volume + change),
            mute: () => controller.toggleMute(),
            leaving: () => controller.leaving(),
            // Moving to another file while casting takes the television along.
            next: (nextFileId) => {
                if (controller.connected) {
                    continueOnTv(browserStorage('sessionStorage'), nextFileId);
                }
            },
        });

        load.addEventListener('click', () => controller.load());
        panel.addEventListener('click', (event) => {
            const button = event.target.closest('button');

            if (button?.dataset.castPlay !== undefined) {
                controller.playPause();
            } else if (button?.dataset.castSkip !== undefined) {
                controller.skip(Number(button.dataset.castSkip));
            } else if (button?.dataset.castMute !== undefined) {
                controller.toggleMute();
            } else if (button?.dataset.castStop !== undefined) {
                controller.stop();
            }
        });
        timeline.addEventListener('input', () => {
            scrubbing = true;
            find('time').textContent = `${clock(Number(timeline.value) * 1000)} / ${clock(controller.durationMs)}`;
        });
        timeline.addEventListener('change', () => {
            scrubbing = false;
            controller.seek(Number(timeline.value) * 1000);
        });
        find('volume').addEventListener('input', (event) => controller.setVolume(Number(event.target.value)));
        audioMenu.addEventListener('change', () => controller.setAudio(Number(audioMenu.value)));
        subtitleMenu.addEventListener('change', () => {
            controller.setSubtitle(subtitleMenu.value === '' ? null : Number(subtitleMenu.value));
        });

        controller.start();
    }

    // Google's script calls this once its framework is there; false in browsers that cannot cast.
    window.__onGCastApiAvailable = (available) => {
        if (available && controller === null) {
            start();
        }
    };

    const script = document.createElement('script');
    script.src = root.dataset.castSdk;
    document.head.append(script);

    return handle;
}
