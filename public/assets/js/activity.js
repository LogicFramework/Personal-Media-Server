// What the server is doing: the indicator in the header of an administrator's
// pages and, on the Jobs page, the live panel. The server renders every text;
// this only asks again and puts the answer in place. Without it the pages show
// what they showed when they loaded.
const WORKING_MS = 3000;
const IDLE_MS = 10000;

export function initActivity() {
    const pill = document.querySelector('[data-activity-pill]');

    if (!pill) {
        return;
    }

    const panel = document.querySelector('[data-activity-panel]');
    const text = pill.querySelector('[data-activity-text]');
    let timer;
    let failures = 0;

    async function refresh() {
        let next = IDLE_MS;

        try {
            const url = panel ? panel.dataset.url : pill.dataset.url;
            const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });

            // The session ended or the page moved: stop asking.
            if (response.redirected || !response.ok || !response.headers.get('Content-Type')?.includes('json')) {
                return;
            }

            const body = await response.json();
            failures = 0;
            pill.dataset.state = body.state;
            text.textContent = body.summary;

            if (panel && typeof body.panel === 'string' && !panel.contains(document.activeElement)) {
                panel.innerHTML = body.panel;
            }

            next = body.state === 'idle' ? IDLE_MS : WORKING_MS;
        } catch {
            failures += 1;
            pill.dataset.state = 'attention';
            next = Math.min(60000, IDLE_MS * (failures + 1));
        }

        schedule(next);
    }

    function schedule(delay) {
        clearTimeout(timer);

        if (document.visibilityState === 'visible') {
            timer = setTimeout(refresh, delay);
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            refresh();
        } else {
            clearTimeout(timer);
        }
    });

    refresh();
}
