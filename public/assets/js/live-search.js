// Results as the visitor types or chooses. Without this module the form submits
// normally, and the address always reflects the filters.
export function initLiveSearch() {
    const form = document.querySelector('[data-live-search]');

    if (!form) {
        return;
    }

    // The results follow each change, so the button that applies them is not shown.
    form.classList.add('pms-live');

    const status = document.querySelector('[data-live-status]');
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
            const results = document.getElementById('results');
            results.replaceChildren(...page.getElementById('results').childNodes);
            history.replaceState(null, '', url);

            if (status) {
                status.textContent = results.querySelector('[data-live-count]')?.textContent.trim() ?? '';
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                window.location.assign(url);
            }
        }
    }

    form.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(refresh, 250);
    });
}
