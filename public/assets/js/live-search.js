// Results as the visitor types. Without this module the form submits normally,
// and the address always reflects the filters.
export function initLiveSearch() {
    const form = document.querySelector('[data-live-search]');

    if (!form) {
        return;
    }

    let timer;
    let pending;

    async function refresh() {
        const url = new URL(form.action);
        url.search = new URLSearchParams(new FormData(form)).toString();
        pending?.abort();
        pending = new AbortController();

        try {
            const response = await fetch(url, { signal: pending.signal });

            // A redirect means the session ended: follow it as a page.
            if (response.redirected || !response.ok) {
                window.location.assign(url);
                return;
            }

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            document.getElementById('results').replaceChildren(...page.getElementById('results').childNodes);
            history.replaceState(null, '', url);
        } catch (error) {
            if (error.name !== 'AbortError') {
                window.location.assign(url);
            }
        }
    }

    form.addEventListener('input', (event) => {
        if (event.target.name === 'q' || event.target.name === 'unwatched') {
            clearTimeout(timer);
            timer = setTimeout(refresh, 250);
        }
    });
}
