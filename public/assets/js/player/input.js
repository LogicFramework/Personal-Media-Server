// Keyboard, mouse and touch (docs/UI-UX.md, Player). In fullscreen the controls
// lie over the picture and step aside while something plays.

const HIDE_AFTER_MS = 3000;
const DOUBLE_TAP_MS = 300;

export function initInput(stage, video, actions) {
    let hideTimer;
    let lastTap = 0;

    const hide = () => stage.classList.add('pms-idle');

    function wake() {
        stage.classList.remove('pms-idle');
        clearTimeout(hideTimer);
        hideTimer = setTimeout(hide, HIDE_AFTER_MS);
    }

    for (const type of ['pointermove', 'keydown', 'focusin', 'input']) {
        stage.addEventListener(type, wake);
    }

    video.addEventListener('pointerup', (event) => {
        if (event.pointerType !== 'touch') {
            if (event.button === 0) {
                wake();
                actions.play();
            }

            return;
        }

        const { left, width } = video.getBoundingClientRect();
        const side = (event.clientX - left) / width;
        const double = event.timeStamp - lastTap < DOUBLE_TAP_MS;
        lastTap = event.timeStamp;

        if (double && (side < 1 / 3 || side > 2 / 3)) {
            wake();
            actions.skip(side < 1 / 3 ? -10 : 10);
        } else if (stage.classList.contains('pms-idle')) {
            wake();
        } else {
            clearTimeout(hideTimer);
            hide();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.ctrlKey || event.metaKey || event.altKey || event.defaultPrevented) {
            return;
        }

        const target = event.target;
        const inMenu = target.closest?.('select, textarea, input:not([type="range"]), .dropdown-menu, .pms-header, .pms-choices');

        if (inMenu) {
            return;
        }

        // A focused button or link keeps Space and Enter; a focused slider its arrows.
        const key = event.key.length === 1 ? event.key.toLowerCase() : event.key;

        if (key === ' ' && target.closest?.('button, a, summary')) {
            return;
        }

        if (key.startsWith('Arrow') && target.matches?.('input[type="range"]')) {
            return;
        }

        // TV mode (tv.js): once a control has the focus the arrows move between the controls, and
        // Down brings the focus to them; on nothing or on the picture left and right still seek.
        // The television's own buttons set the volume.
        if (key.startsWith('Arrow') && 'tv' in document.documentElement.dataset
            && (key === 'ArrowUp' || key === 'ArrowDown' || !(target === document.body || target.matches?.('video')))) {
            return;
        }

        const handlers = {
            ' ': actions.play,
            k: actions.play,
            ArrowLeft: () => actions.skip(-10),
            ArrowRight: () => actions.skip(10),
            ArrowUp: () => actions.volume(0.1),
            ArrowDown: () => actions.volume(-0.1),
            f: actions.fullscreen,
            m: actions.mute,
            c: actions.subtitles,
            n: actions.next,
            // In fullscreen the browser takes Escape itself.
            Escape: actions.back,
        };

        if (handlers[key] && !(event.repeat && (key === ' ' || key === 'k'))) {
            event.preventDefault();
            wake();
            handlers[key]();
        }
    });
}
