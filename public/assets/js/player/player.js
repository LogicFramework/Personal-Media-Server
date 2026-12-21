// The player page: controls, menus, keyboard and touch (docs/UI-UX.md, Player).
//
// The player dispatches "pms:playback" on its root element, which bubbles:
// {state: 'playing'|'paused'|'ended', positionMs, durationMs, mediaFileId,
// sessionId, streamUrl}. It is sent when the state changes, after a seek, every
// 10 s while playing and when a session ends. The same moments are reported to
// the server (progress.js) once something has been played or moved. The position
// to begin at comes from data-start-ms; at the end of a file the following part
// or episode is offered (next.js). Where casting is on, cast-view.js adds the
// Cast button and takes over while the television plays the file.

import { Playback } from './playback.js';
import { Subtitles } from './subtitles.js';
import { StyledRenderer, loadJassub, styledSupported } from './styled-subtitles.js';
import { clock, audioLabel, subtitleLabel } from './labels.js';
import { initInput } from './input.js';
import { ProgressReporter } from './progress.js';
import { initNext } from './next.js';
import { PlayerMemory, browserStorage, trackId } from './memory.js';
import { initMediaSession } from './media-session.js';
import { activeMarker } from './markers.js';
import { pointerFraction, previewLeft, thumbnailAt } from './thumbnails.js';
import { initRemoteControl } from './remote.js';
import { NightMode, nightSupported } from './night.js';
import { saveNightAudio } from './api.js';
import { hasMediaSource } from './capabilities.js';
import { initParty } from './party.js';
import { takeContinue } from './cast-media.js';
import { initChoosers } from './choosers.js';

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
    initChoosers(root);
    const progress = new ProgressReporter();
    const playback = new Playback(video, {
        fileId,
        hlsUrl: root.dataset.hls,
        startMs: Number(root.dataset.startMs),
        release: releaseSession,
    });
    const next = initNext(root, {
        titleId: Number(root.dataset.title) || null,
        fileId,
        nextPartFileId: Number(root.dataset.nextPart) || null,
        strings,
        beforeGo: (offer) => cast?.next(offer.fileId),
    });
    // Set once Google Cast is on for this page (cast-view.js).
    let cast = null;
    const resumeOnTv = takeContinue(browserStorage('sessionStorage'), fileId);
    const memory = new PlayerMemory(browserStorage());
    // ASS/SSA with their styles where the browser can; JASSUB is fetched only then.
    const canStyle = styledSupported(window);
    const styledToggle = find('styled');
    const subtitles = new Subtitles(video, {
        styled: canStyle ? new StyledRenderer(video, () => loadJassub(root.dataset.jassub)) : null,
        context: () => ({
            enabled: memory.styledSubtitles(),
            supported: canStyle,
            casting: Boolean(cast?.active),
            pictureInPicture: document.pictureInPictureElement === video,
        }),
    });
    const speedMenu = find('speed');
    const pip = find('pip');
    // The tracks the profile prefers, as the page names them.
    playback.audioIndex = trackId(root.dataset.audioIndex);
    playback.subtitleId = trackId(root.dataset.subtitleId);

    let scrubbing = false;
    let ended = false;
    // Opening a page is not watching: nothing is reported before something plays or is moved.
    let engaged = false;
    let lastSubtitle = playback.subtitleId;

    // ---- What the controls show ----

    function renderTime() {
        const duration = playback.durationMs;
        const position = Math.min(playback.positionMs, duration || Infinity);

        timeline.max = String(Math.round(duration / 1000));

        if (!scrubbing) {
            timeline.value = String(Math.round(position / 1000));
        }

        renderMarker(position);

        const shown = scrubbing ? Number(timeline.value) * 1000 : position;
        // Until the stream says how long it is, the length is a dash rather than a wrong 0:00.
        const length = duration > 0 ? clock(duration) : '–:––';
        find('time').textContent = `${clock(shown)} / ${length}`;
        timeline.setAttribute('aria-valuetext', `${clock(shown)} / ${length}`);
        renderMediaSession();
    }

    // "Skip intro" or "Skip credits" while the position is inside one.
    const skipMarker = find('skip-marker');
    let marker = null;

    function renderMarker(position) {
        marker = scrubbing || ended ? null : activeMarker(playback.session?.markers, position);
        skipMarker.hidden = marker === null;

        if (marker) {
            skipMarker.textContent = marker.kind === 'intro' ? strings.skipIntro : strings.skipCredits;
        }
    }

    // The frame at the place being looked for, above the seek bar, while the file has frames.
    const thumb = find('thumb');
    const thumbFrame = find('thumb-frame');
    let thumbTimer = 0;

    function showThumb(fraction) {
        const duration = playback.durationMs;
        const frame = duration > 0 ? thumbnailAt(playback.session?.thumbnails, fraction * duration) : null;

        if (!frame) {
            thumb.hidden = true;

            return;
        }

        thumbFrame.style.width = `${frame.width}px`;
        thumbFrame.style.height = `${frame.height}px`;
        thumbFrame.style.backgroundImage = `url("${frame.url}")`;
        thumbFrame.style.backgroundSize = `${frame.sheetWidth}px ${frame.sheetHeight}px`;
        thumbFrame.style.backgroundPosition = `-${frame.x}px -${frame.y}px`;
        find('thumb-time').textContent = clock(fraction * duration);
        thumb.hidden = false;
        thumb.style.left = `${previewLeft(fraction, timeline.clientWidth, frame.width)}px`;
    }

    function hideThumb() {
        clearTimeout(thumbTimer);
        thumb.hidden = true;
    }

    // A mouse or pen shows the frame where it points; a finger shows it while dragging (below).
    timeline.addEventListener('pointermove', (event) => {
        if (event.pointerType !== 'touch' && !scrubbing) {
            showThumb(pointerFraction(event.clientX, timeline.getBoundingClientRect()));
        }
    });
    timeline.addEventListener('pointerleave', () => {
        if (!scrubbing) {
            hideThumb();
        }
    });

    skipMarker.addEventListener('click', () => {
        if (marker) {
            seekTo(marker.endMs);
        }
    });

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

        find('big-play').hidden = playing || !playback.ready || next.visible;
        stage.classList.toggle('pms-playing', playing);
        renderMediaSession();
    }

    function renderMediaSession() {
        media.update({
            playing: !video.paused && !video.ended,
            positionMs: playback.positionMs,
            durationMs: playback.durationMs,
            rate: video.playbackRate,
        });
    }

    function renderVolume() {
        find('volume').value = String(video.muted ? 0 : video.volume);
        toggleIcon(find('mute'), video.muted || video.volume === 0);
    }

    // A busy status shows the spinner too; the cover only while the stream is first prepared.
    // The cover is left as it is unless told: it stays behind the play button until playback starts.
    function status(text, { busy = false, cover = null } = {}) {
        const element = find('status');
        find('status-text').textContent = text;
        find('spinner').hidden = !busy;
        element.hidden = text === '';

        if (cover !== null) {
            showCover(cover);
        }
    }

    // The picture is loaded by the browser on its own; it never waits for the stream.
    function showCover(on) {
        const picture = root.querySelector('[data-cover]');

        if (picture) {
            picture.hidden = !on || !picture.complete || picture.naturalWidth === 0;
            picture.dataset.wanted = on ? '1' : '';
        }
    }

    function notice(text) {
        const element = find('notice');
        element.textContent = text;
        element.hidden = text === '';
    }

    // A picture that arrives late shows if it is still wanted; one that fails never shows.
    root.querySelector('[data-cover]')?.addEventListener('load', (event) => {
        showCover(event.target.dataset.wanted === '1');
    });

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
        // One track or none: its name as text, not a list with nothing to choose.
        find('audio-menu').hidden = false;
        find('audio-menu').toggleAttribute('data-fixed', audioMenu.disabled);
        find('audio-value').textContent = audioMenu.options[0]?.text ?? '';

        subtitleMenu.replaceChildren(
            option('', tracks.length ? strings.subtitlesOff : strings.noSubtitles),
            ...tracks.map((track, i) => option(String(track.id), subtitleLabel(track, i, strings, locale), {
                selected: track.id === playback.subtitleId,
                disabled: track.url === null && !track.burn_in,
            })),
        );
        subtitleMenu.disabled = tracks.length === 0;
        find('subtitle-menu').hidden = tracks.length === 0;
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
        find('styled-option').hidden = !(canStyle && track?.styled_url);
        styledToggle.checked = memory.styledSubtitles();
        notice('');
        // A delay belongs to the subtitle it was set for.
        subtitles.delayMs = track ? memory.delay(track.id) : 0;
        renderDelay();

        subtitles.show(track, playback.cueShift, (state) => {
            notice(state === 'preparing' ? strings.subtitlePreparing : state === 'failed' ? strings.subtitleFailed : '');
        });
    }

    function chooseSubtitle(id) {
        // A picture subtitle is part of the video: adding or removing it needs a new session.
        const restart = playback.session?.subtitles.some((t) => t.burn_in && (t.id === id) !== t.selected) ?? false;

        playback.subtitleId = id;
        lastSubtitle = id ?? lastSubtitle;
        subtitleMenu.value = id === null ? '' : String(id);

        if (restart) {
            playback.open(playback.positionMs, { autoplay: !video.paused });
        } else if (playback.ready) {
            showSubtitle();
        }
    }

    function toggleSubtitles() {
        if (playback.subtitleId !== null) {
            chooseSubtitle(null);
            return;
        }

        const available = playback.session?.subtitles.filter((t) => t.url !== null || t.burn_in) ?? [];
        // A picture subtitle only when it was chosen before: it restarts the stream.
        const track = available.find((t) => t.id === lastSubtitle) ?? available.find((t) => t.url !== null);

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
            if (cast?.active) {
                cast.playPause();
                return;
            }

            if (!playback.ready) {
                return;
            }

            if (ended) {
                ended = false;
                next.dismiss();
                playback.seek(0).then(() => video.play().catch(() => {}));
            } else if (video.paused) {
                video.play().catch(() => {});
            } else {
                video.pause();
            }
        },
        skip(seconds) {
            if (cast?.active) {
                cast.skip(seconds);
            } else {
                const target = Math.max(0, playback.positionMs + seconds * 1000);

                // A step with the arrows or a remote shows where it lands, for a moment.
                if (playback.durationMs > 0) {
                    showThumb(Math.min(1, target / playback.durationMs));
                    clearTimeout(thumbTimer);
                    thumbTimer = setTimeout(hideThumb, 1500);
                }

                seekTo(target);
            }
        },
        next() {
            next.playNext();
        },
        volume(change) {
            if (cast?.active) {
                cast.volume(change);
                return;
            }

            video.volume = Math.min(1, Math.max(0, video.volume + change));
            video.muted = false;
        },
        mute() {
            if (cast?.active) {
                cast.mute();
            } else {
                video.muted = !video.muted;
            }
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
            // Escape first closes the offer of what comes next.
            if (next.visible) {
                next.dismiss();
                renderState();
                return;
            }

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
        } else if (button.dataset.pip !== undefined) {
            togglePictureInPicture();
        } else if (button.dataset.fullscreen !== undefined) {
            actions.fullscreen();
        } else if (button.dataset.delayStep !== undefined) {
            subtitles.delayBy(Number(button.dataset.delayStep) * DELAY_STEP_MS);
            memory.saveDelay(playback.subtitleId, subtitles.delayMs);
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

        // Dragging, or the arrow keys of a keyboard or a television remote, move the value.
        const max = Number(timeline.max);
        showThumb(max > 0 ? Number(timeline.value) / max : 0);
        clearTimeout(thumbTimer);
        thumbTimer = setTimeout(hideThumb, 1500);
    });
    timeline.addEventListener('change', () => {
        scrubbing = false;
        hideThumb();
        seekTo(Number(timeline.value) * 1000);
    });
    timeline.addEventListener('blur', hideThumb);
    find('volume').addEventListener('input', (event) => {
        video.volume = Number(event.target.value);
        video.muted = false;
    });
    audioMenu.addEventListener('change', () => {
        playback.audioIndex = Number(audioMenu.value);
        // Another track needs another session.
        playback.open();
    });
    // A subtitle found on the internet: the open session can already deliver it.
    root.addEventListener('pms:subtitle-added', ({ detail }) => {
        const session = playback.session;

        if (!session || session.subtitles.some((t) => t.id === detail.id)) {
            return;
        }

        const base = session.url.replace(/\/(file|hls\/[^/]*)$/, '');
        const styled = ['ass', 'ssa'].includes(String(detail.format).toLowerCase());
        session.subtitles.push({
            ...detail,
            url: `${base}/subtitles/${detail.id}.vtt`,
            styled_url: styled ? `${base}/subtitles/${detail.id}.ass` : null,
            selected: false,
        });
        renderTracks();
        chooseSubtitle(detail.id);
    });

    subtitleMenu.addEventListener('change', () => {
        chooseSubtitle(subtitleMenu.value === '' ? null : Number(subtitleMenu.value));
    });
    styledToggle.addEventListener('change', () => {
        memory.saveStyledSubtitles(styledToggle.checked);
        subtitles.refresh();
    });

    const previousLink = root.querySelector('a[rel="prev"]');
    const hasNext = root.querySelector('a[rel="next"]') !== null || Boolean(Number(root.dataset.nextPart));
    const media = initMediaSession(
        { title: root.querySelector('h1').textContent, artwork: root.querySelector('[data-cover]')?.src ?? null },
        {
            play: () => video.paused && actions.play(),
            pause: () => video.paused || actions.play(),
            skip: (seconds) => actions.skip(seconds),
            seek: (milliseconds) => seekTo(milliseconds),
            previous: previousLink ? () => window.location.assign(previousLink.href) : null,
            next: hasNext ? () => actions.next() : null,
        },
    );

    // ---- Playback and the video element ----

    playback.addEventListener('loading', (event) => {
        subtitles.clear();
        next.dismiss();
        notice('');
        find('mode').textContent = '';
        find('reasons').replaceChildren();
        find('failure').hidden = true;
        const seeking = event.detail === 'seeking';
        status(seeking ? strings.seeking : strings.preparing, { busy: true, cover: !seeking });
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
        status('', { cover: false });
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

        if (detail.code === 'subtitle_unavailable') {
            playback.subtitleId = null;
        }

        renderState();
    });

    function announce(state, session, positionMs, durationMs) {
        root.dispatchEvent(new CustomEvent('pms:playback', {
            bubbles: true,
            detail: {
                state,
                positionMs,
                durationMs,
                mediaFileId: fileId,
                sessionId: session.id,
                streamUrl: session.url,
            },
        }));
    }

    function report(state) {
        if (!playback.ready) {
            return;
        }

        const duration = playback.durationMs;
        const position = state === 'ended' && duration ? duration : playback.positionMs;
        announce(state, playback.session, position, duration);

        if (engaged) {
            progress.report(playback.session.url, position, state);
        }
    }

    // A session is closing: the page is left, or another one takes over.
    function releaseSession(session, positionMs) {
        const duration = session.duration_ms ?? 0;
        const state = ended ? 'ended' : 'paused';
        const position = ended && duration ? duration : positionMs;
        announce(state, session, position, duration);

        return engaged ? progress.release(session.url, position, state) : null;
    }

    async function seekTo(positionMs) {
        engaged = true;
        ended = false;
        next.dismiss();
        const done = playback.seek(positionMs);
        renderTime();
        await done;
        // A seek that needed a new run reports when that run is ready.
        report(video.paused ? 'paused' : 'playing');
    }

    video.addEventListener('playing', () => {
        ended = false;
        engaged = true;
        next.dismiss();
        status('', { cover: false });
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
        next.offer().then(renderState);
    });
    video.addEventListener('waiting', () => {
        if (playback.ready) {
            status(strings.buffering, { busy: true });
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
    video.addEventListener('volumechange', () => {
        renderVolume();
        memory.saveVolume(video.volume, video.muted);
    });
    speedMenu.addEventListener('change', () => {
        // A new source starts at the default rate, so both are set.
        video.defaultPlaybackRate = Number(speedMenu.value);
        video.playbackRate = Number(speedMenu.value);
    });
    video.addEventListener('ratechange', () => {
        speedMenu.value = String(video.playbackRate);
        renderMediaSession();
    });
    // The picture-in-picture window has the video without the canvas: plain text there.
    video.addEventListener('enterpictureinpicture', () => {
        toggleIcon(pip, true);
        subtitles.refresh();
    });
    video.addEventListener('leavepictureinpicture', () => {
        toggleIcon(pip, false);
        subtitles.refresh();
    });
    setInterval(() => {
        if (!video.paused && !video.ended) {
            report('playing');
        }
    }, REPORT_MS);

    document.addEventListener('fullscreenchange', () => {
        toggleIcon(find('fullscreen'), document.fullscreenElement === stage);
    });

    // A phone may drop a hidden page without ever saying that it is left.
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden' && cast?.active) {
            cast.leaving();
        } else if (document.visibilityState === 'hidden' && !ended) {
            report(video.paused ? 'paused' : 'playing');
        }
    });
    window.addEventListener('pagehide', () => {
        next.dismiss();
        // The television plays on; its position is reported once more.
        cast?.leaving();
        // Closing the session carries the last report (releaseSession).
        playback.suspend();
    });
    root.addEventListener('pms:next-cancelled', renderState);
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && !cast?.active) {
            playback.open(undefined, { autoplay: false });
        }
    });

    function togglePictureInPicture() {
        if (document.pictureInPictureElement) {
            document.exitPictureInPicture().catch(() => {});
        } else {
            // Refused before the picture is known: the next click works.
            video.requestPictureInPicture().catch(() => {});
        }
    }

    pip.hidden = !document.pictureInPictureEnabled;
    const kept = memory.volume();

    if (kept) {
        video.volume = kept.volume;
        video.muted = kept.muted;
    }

    // ---- Google Cast ----

    if (root.dataset.castSdk) {
        for (const link of root.querySelectorAll('a[data-episode-link]')) {
            link.addEventListener('click', () => cast?.next(Number(link.pathname.split('/').pop())));
        }

        import('./cast-view.js').then(({ initCast }) => {
            cast = initCast(root, {
                current: () => ({
                    positionMs: ended ? 0 : playback.positionMs,
                    audioIndex: playback.audioIndex,
                    subtitleId: playback.subtitleId,
                }),
                handOff: async () => {
                    next.dismiss();
                    subtitles.clear();
                    video.pause();
                    await playback.suspend();
                    find('failure').hidden = true;
                    renderState();
                },
                resume: (positionMs, tracks) => {
                    ended = false;
                    playback.audioIndex = tracks.audioIndex ?? playback.audioIndex;
                    playback.subtitleId = tracks.subtitleId === undefined ? playback.subtitleId : tracks.subtitleId;
                    playback.open(positionMs, { autoplay: false });
                },
                finished: () => next.offer(),
                status,
            }, { strings, locale, fileId, resumeWanted: resumeOnTv });
        });
    }

    initInput(stage, video, actions);
    renderVolume();
    renderDelay();
    initParty(root, { video, fileId, strings, position: () => playback.positionMs, seekTo });

    // Night mode for sound: remembered for the person, built at the first click or key press.
    const nightButton = find('night');
    const night = new NightMode(video);
    // Until the first click or key press, a remembered choice shows as on though nothing is routed yet.
    let nightWoken = false;

    function renderNight() {
        const supported = nightSupported({
            audioContext: 'AudioContext' in window || 'webkitAudioContext' in window,
            nativeHls: !hasMediaSource() && video.canPlayType('application/vnd.apple.mpegurl') !== '',
            hls: (playback.session?.mode ?? 'direct') !== 'direct',
            casting: Boolean(cast?.active),
        });
        nightButton.hidden = !supported;
        const pressed = night.enabled || (root.dataset.nightAudio === '1' && !nightWoken);
        nightButton.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        nightButton.classList.toggle('active', pressed);

        return supported;
    }

    if (root.dataset.nightAudio === '1') {
        // Remembered: on as soon as a person does something, which lets the sound be routed. A
        // press of the night button itself is left to its own handler.
        const wanted = (event) => {
            nightWoken = true;

            if (!nightButton.contains(event.target) && renderNight()) {
                night.set(true);
                renderNight();
            }
        };
        document.addEventListener('pointerdown', wanted, { once: true, capture: true });
        document.addEventListener('keydown', wanted, { once: true, capture: true });
    }

    nightButton.addEventListener('click', () => {
        const on = !(night.enabled || (root.dataset.nightAudio === '1' && !nightWoken));
        nightWoken = true;
        root.dataset.nightAudio = on ? '1' : '0';
        night.set(on);
        renderNight();
        saveNightAudio(on);
    });
    video.addEventListener('loadedmetadata', renderNight);
    setInterval(renderNight, 2000);

    // A phone of the same account can control this player (/remote).
    const choices = (menu, key) => [...menu.options]
        .filter((option) => option.value !== '' && !option.disabled)
        .map((option) => ({ [key]: Number(option.value), label: option.textContent, selected: option.selected }));
    initRemoteControl({
        fileId,
        state: () => ({
            title: root.querySelector('h1')?.textContent.trim() ?? '',
            playing: cast?.active ? !cast.paused : !video.paused && !video.ended,
            position_ms: Math.max(0, Math.round(cast?.active ? cast.positionMs : playback.positionMs)),
            duration_ms: playback.durationMs > 0 ? Math.round(playback.durationMs) : null,
            audio: audioMenu.disabled ? [] : choices(audioMenu, 'index'),
            subtitles: choices(subtitleMenu, 'id'),
            marker: marker?.kind ?? null,
            has_next: hasNext,
        }),
        apply: async (plan) => {
            switch (plan.type) {
                case 'play':
                case 'pause':
                    actions.play();
                    break;
                case 'seek':
                    await (cast?.active ? cast.seek(plan.ms) : seekTo(plan.ms));
                    break;
                case 'skipMarker':
                    skipMarker.click();
                    break;
                case 'next':
                    actions.next();
                    break;
                case 'audio':
                    audioMenu.value = String(plan.index);
                    audioMenu.dispatchEvent(new Event('change'));
                    break;
                case 'subtitle':
                    subtitleMenu.value = plan.id === null ? '' : String(plan.id);
                    subtitleMenu.dispatchEvent(new Event('change'));
                    break;
                default:
            }
        },
    });
    // A page that is about to go on the television does not also start playing here; in a watch
    // party the party says where to be and whether to play.
    playback.open(Number(root.dataset.startMs), { autoplay: !resumeOnTv && !root.dataset.party });
}
