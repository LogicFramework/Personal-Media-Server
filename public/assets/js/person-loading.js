/**
 * A person's page while TMDB's answer is on its way: the page asks for itself again every few
 * seconds, and as soon as the new copy no longer waits, its content takes the place of this one,
 * without reloading. After a minute and a half it stops and says that TMDB is not answering.
 */
const EVERY = 2500;
const GIVE_UP = 90000;

export function initPersonLoading() {
    const loading = document.querySelector('[data-person-loading]');

    if (!loading) {
        return;
    }

    const started = Date.now();

    const ask = async () => {
        try {
            const response = await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' });

            if (response.ok) {
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const fresh = page.querySelector('[data-person]');

                if (fresh && !fresh.querySelector('[data-person-loading]')) {
                    document.querySelector('[data-person]')?.replaceWith(document.adoptNode(fresh));

                    return;
                }
            }
        } catch {
            // Asked again below.
        }

        if (Date.now() - started >= GIVE_UP) {
            loading.querySelector('[data-person-spinner]')?.remove();
            loading.querySelector('[data-person-loading-text]').textContent = loading.dataset.labelSlow ?? '';

            return;
        }

        setTimeout(ask, EVERY);
    };

    setTimeout(ask, EVERY);
}
