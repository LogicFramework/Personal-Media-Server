// The player page: controls, menus, keyboard and touch (docs/UI-UX.md, Player).
//
// For progress and history (TASKS T6.5) the player dispatches "pms:playback" on
// its root element, which bubbles: {state: 'playing'|'paused'|'ended',
// positionMs, durationMs, mediaFileId, sessionId, streamUrl}. It is sent when
// the state changes, every 10 s while playing and when the page is left. The
// position to begin at comes from data-start-ms.

import { Playback } from './playback.js';
import { Subtitles } from './subtitles.js';
import { clock, audioLabel, subtitleLabel } from './labels.js';
import { initInput } from './input.js';

const REPORT_MS = 10_000;
const DELAY_STEP_MS = 250;

export function initPlayer(root = document.querySelector('[data-player]')) {
    if (!root) {
        return;
    }

    const strings = JSON.parse(root.dataset.strings);
    const locale = document.documentElement.lang || 'en';
    const find = (name) => root.querySelector(`[data-${name}]`);
    const video = find('video');
    const stage = find('stage');
    const timeline = find('timeline');
    const audioMenu = find('audio');
    const subtitleMenu = find('subtitles');
    const fileId = Number(root.dataset.file);
    const playback = new Playback(video, { fileId, hlsUrl: root.dataset.hls, startMs: Number(root.dataset.startMs) });
    const subtitles = new Subtitles(video);

    let scrubbing = false;
    let ended = false;
    let lastSubtitle = null;

    // ---- What the controls show ----

    function renderTime() {
        const duration = playback.durationMs;
        const position = Math.min(playback.positionMs, duration || Infinity);

        timeline.max = String(Math.round(duration / 1000));

        if (!scrubbing) {
            timeline.value = String(Math.round(position / 1000));
        }

        const shown = scrubbing ? Number(timeline.value) * 1000 : position;
        find('time').textContent = `${clock(shown)} / ${clock(duration)}`;
        timeline.setAttribute('aria-valuetext', `${clock(shown)} / ${clock(duration)}`);
    }

    function toggleIcon(button, on) {
        button.querySelector('[data-when="off"]').hidden = on;
        button.querySelector('[data-when="on"]').hidden = !on;
        button.setAttribute('aria-label', on ? button.dataset.labelOn : button.dataset.labelOff);
        button.title = button.getAttribute('aria-label');
    }

    function renderState() {
        const playing = !video.paused && !video.ended;

        for (const button of root.querySelectorAll('[data-play]')) {
            if (button.querySelector('[data-when]')) {
                toggleIcon(button, playing);
            }
        }

        find('big-play').hidden = playing || !playback.ready;
        stage.classList.toggle('pms-playing', playing);
    }

    function renderVolume() {
        find('volume').value = String(video.muted ? 0 : video.volume);
        toggleIcon(find('mute'), video.muted || video.volume === 0);
    }

    function status(text) {
        const element = find('status');
        element.textContent = text;
        element.hidden = text === '';
    }

    function notice(text) {
        const element = find('notice');
        element.textContent = text;
        element.hidden = text === '';
    }

    // ---- Tracks ----

    function option(value, label, { selected = false, disabled = false } = {}) {
        const element = new Option(label, value, selected, selected);
        element.disabled = disabled;

        return element;
    }

    function renderTracks() {
        const { audio_tracks: audio, subtitles: tracks } = playback.session;

        audioMenu.replaceChildren(...(audio.length
            ? audio.map((track, i) => option(String(track.index), audioLabel(track, i, strings, locale), { selected: track.selected }))
            : [option('', strings.noAudio)]));
        audioMenu.disabled = audio.length < 2;

        subtitleMenu.replaceChildren(
            option('', tracks.length ? strings.subtitlesOff : strings.noSubtitles),
            ...tracks.map((track, i) => option(String(track.id), subtitleLabel(track, i, strings, locale), {
                selected: track.id === playback.subtitleId,
                disabled: track.url === null,
            })),
        );
        subtitleMenu.disabled = tracks.length === 0;
    }

    function renderMode() {
        const { mode, reasons } = playback.session;

        find('mode').textContent = strings.modes[mode] ?? mode;
        find('reasons').replaceChildren(...reasons.map((reason) => {
            const item = document.createElement('li');
            item.textContent = strings.reasons[reason] ?? reason;

            return item;
        }));
    }

    function showSubtitle() {
        const track = playback.session?.subtitles.find((t) => t.id === playback.subtitleId && t.url !== null) ?? null;
        find('delay').hidden = track === null;
        notice('');

        subtitles.show(track, playback.cueShift, (state) => {
            notice(state === 'preparing' ? strings.subtitlePreparing : state === 'failed' ? strings.subtitleFailed : '');
        });
    }

    function chooseSubtitle(id) {
        playback.subtitleId = id;
        lastSubtitle = id ?? lastSubtitle;
        subtitleMenu.value = id === null ? '' : String(id);

        if (playback.ready) {
            showSubtitle();
        }
    }

    function toggleSubtitles() {
        if (playback.subtitleId !== null) {
            chooseSubtitle(null);
            return;
        }

        const available = playback.session?.subtitles.filter((t) => t.url !== null) ?? [];
        const track = available.find((t) => t.id === lastSubtitle) ?? available[0];

        if (track) {
            chooseSubtitle(track.id);
        }
    }

    function renderDelay() {
        const seconds = new Intl.NumberFormat(locale, { signDisplay: 'exceptZero', maximumFractionDigits: 2 })
            .format(subtitles.delayMs / 1000);
        find('delay-value').textContent = strings.delayValue.replace('{value}', seconds);
    }

    // ---- Actions ----

    const actions = {
        play() {
            if (!playback.ready) {
                return;
            }

            if (ended) {
                ended = false;
                playback.seek(0).then(() => video.play().catch(() => {}));
            } else if (video.paused) {
                video.play().catch(() => {});
            } else {
                video.pause();
            }
        },
        skip(seconds) {
            ended = false;
            playback.seek(playback.positionMs + seconds * 1000);
            renderTime();
        },
        volume(change) {
            video.volume = Math.min(1, Math.max(0, video.volume + change));
            video.muted = false;
        },
        mute() {
            video.muted = !video.muted;
        },
        subtitles: toggleSubtitles,
        fullscreen() {
            if (document.fullscreenElement) {
                document.exitFullscreen();
            } else if (stage.requestFullscreen) {
                stage.requestFullscreen().catch(() => {});
            } else {
                // iPhone: only the video element itself can fill the screen.
                video.webkitEnterFullscreen?.();
            }
        },
        back() {
            window.location.assign(find('back').href);
        },
    };

    root.addEventListener('click', (event) => {
        const button = event.target.closest('button');

        if (!button) {
            return;
        }

        if (button.dataset.play !== undefined) {
            actions.play();
        } else if (button.dataset.skip !== undefined) {
            actions.skip(Number(button.dataset.skip));
        } else if (button.dataset.mute !== undefined) {
            actions.mute();
        } else if (button.dataset.fullscreen !== undefined) {
            actions.fullscreen();
        } else if (button.dataset.delayStep !== undefined) {
            subtitles.delayBy(Number(button.dataset.delayStep) * DELAY_STEP_MS);
            renderDelay();
        } else if (button.dataset.retry !== undefined) {
            playback.open();
        } else if (button.dataset.convert !== undefined) {
            playback.compatible = true;
            playback.open();
        }
    });

    timeline.addEventListener('input', () => {
        scrubbing = true;
        renderTime();
    });
    timeline.addEventListener('change', () => {
        scrubbing = false;
        ended = false;
        playback.seek(Number(timeline.value) * 1000);
        renderTime();
    });
    find('volume').addEventListener('input', (event) => {
        video.volume = Number(event.target.value);
        video.muted = false;
    });
    audioMenu.addEventListener('change', () => {
        playback.audioIndex = Number(audioMenu.value);
        // Another track needs another session.
        playback.open();
    });
    subtitleMenu.addEventListener('change', () => {
        chooseSubtitle(subtitleMenu.value === '' ? null : Number(subtitleMenu.value));
    });

    // ---- Playback and the video element ----

    playback.addEventListener('loading', (event) => {
        subtitles.clear();
        notice('');
        find('mode').textContent = '';
        find('reasons').replaceChildren();
        find('failure').hidden = true;
        status(event.detail === 'seeking' ? strings.seeking : strings.preparing);
        renderState();
        renderTime();
    });

    playback.addEventListener('ready', () => {
        status('');
        renderTracks();
        renderMode();
        showSubtitle();
        renderState();
        renderTime();
    });

    playback.addEventListener('failure', ({ detail }) => {
        status('');
        subtitles.clear();

        if (detail.status === 401) {
            // The sign-in ended: reloading leads to the sign-in page and back.
            window.location.reload();
            return;
        }

        if (detail.code === 'profile_required') {
            window.location.assign('/profiles');
            return;
        }

        find('failure-text').textContent = detail.message || strings.errors[detail.code] || strings.errors.playback_failed;
        find('convert').hidden = !detail.convertible;
        find('failure').hidden = false;

        // A refused track choice can be taken back.
        if (playback.audioIndex !== null && detail.status === 422) {
            playback.audioIndex = null;
        }

        renderState();
    });

    function report(state) {
        if (!playback.ready) {
            return;
        }

        root.dispatchEvent(new CustomEvent('pms:playback', {
            bubbles: true,
            detail: {
                state,
                positionMs: state === 'ended' ? playback.durationMs : playback.positionMs,
                durationMs: playback.durationMs,
                mediaFileId: fileId,
                sessionId: playback.session.id,
                streamUrl: playback.session.url,
            },
        }));
    }

    video.addEventListener('playing', () => {
        ended = false;
        status('');
        renderState();
        report('playing');
    });
    video.addEventListener('pause', () => {
        renderState();

        if (!video.ended) {
            report('paused');
        }
    });
    video.addEventListener('ended', () => {
        ended = true;
        renderState();
        report('ended');
    });
    video.addEventListener('waiting', () => {
        if (playback.ready) {
            status(strings.buffering);
        }
    });
    video.addEventListener('canplay', () => {
        if (playback.ready) {
            status('');
        }
    });
    video.addEventListener('seeked', renderTime);
    video.addEventListener('timeupdate', renderTime);
    video.addEventListener('durationchange', renderTime);
    video.addEventListener('volumechange', renderVolume);
    setInterval(() => {
        if (!video.paused && !video.ended) {
            report('playing');
        }
    }, REPORT_MS);

    document.addEventListener('fullscreenchange', () => {
        toggleIcon(find('fullscreen'), document.fullscreenElement === stage);
    });

    window.addEventListener('pagehide', () => {
        report('paused');
        playback.suspend();
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            playback.open(undefined, { autoplay: false });
        }
    });

    initInput(stage, video, actions);
    renderVolume();
    renderDelay();
    playback.open(Number(root.dataset.startMs));
}
