// The last step of the assistant: what the server is doing, asked again while it works. The
// server renders the text (GET /admin/jobs/status); without this the page shows what it showed
// when it loaded.
const WORKING_MS = 3000;
const IDLE_MS = 10000;

const line = document.querySelector('[data-welcome-activity]');

async function refresh() {
    let next = IDLE_MS;

    try {
        const response = await fetch(line.dataset.url, { headers: { Accept: 'application/json' }, cache: 'no-store' });

        // The session ended or the page moved: stop asking.
        if (response.redirected || !response.ok || !response.headers.get('Content-Type')?.includes('json')) {
            return;
        }

        const body = await response.json();
        line.textContent = body.summary;
        next = body.state === 'idle' ? IDLE_MS : WORKING_MS;
    } catch {
        next = IDLE_MS * 3;
    }

    if (document.visibilityState === 'visible') {
        setTimeout(refresh, next);
    }
}

if (line) {
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            refresh();
        }
    });
    setTimeout(refresh, WORKING_MS);
}
