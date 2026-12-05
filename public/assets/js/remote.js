// The casting interface of the design preview: mini bar and full-screen remote.
// Nothing is sent to a device; the Cast sender replaces this (docs/STREAMING.md).
const KEY = 'pms_preview_cast';

function read() {
    try {
        return JSON.parse(sessionStorage.getItem(KEY));
    } catch {
        return null;
    }
}

export function initRemote() {
    const bar = document.querySelector('[data-minibar]');

    if (!bar) {
        return;
    }

    const position = document.getElementById('remote-position');

    function render(state) {
        bar.hidden = !state;

        if (!state) {
            sessionStorage.removeItem(KEY);
            return;
        }

        sessionStorage.setItem(KEY, JSON.stringify(state));

        for (const target of document.querySelectorAll('[data-now]')) {
            target.textContent = state.name;
        }

        document.querySelector('[data-now-art]').className = `pms-art pms-art-${Number(state.art) || 1}`;

        for (const button of document.querySelectorAll('[data-toggle-play]')) {
            button.setAttribute('aria-label', state.paused ? button.dataset.labelPlay : button.dataset.labelPause);
            button.querySelector('[data-when="playing"]').hidden = state.paused;
            button.querySelector('[data-when="paused"]').hidden = !state.paused;
        }
    }

    document.addEventListener('click', (event) => {
        const button = event.target.closest('button');

        if (!button) {
            return;
        }

        if (button.dataset.cast !== undefined) {
            render({ name: button.dataset.cast, art: button.dataset.art, paused: false });
        } else if (button.dataset.togglePlay !== undefined) {
            const state = read();

            if (state) {
                render({ ...state, paused: !state.paused });
            }
        } else if (button.dataset.seek !== undefined) {
            position.valueAsNumber += Number(button.dataset.seek) / 10;
        } else if (button.dataset.stop !== undefined) {
            render(null);
        }
    });

    render(read());
}
