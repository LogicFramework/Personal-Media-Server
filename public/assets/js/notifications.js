// The header bell (docs/UI-UX.md, Notifications). The server renders the list and every text;
// this loads it into the menu when the menu opens, and marks notifications read through the API.
// Without JavaScript the bell is a link to /notifications, whose forms do the same.

/** What the bell shows for a number of unread notifications; '' hides the count. */
export function badgeText(count) {
    const n = Number.isFinite(count) ? Math.max(0, Math.floor(count)) : 0;

    if (n === 0) {
        return '';
    }

    return n > 99 ? '99+' : String(n);
}

/** The body of POST /api/v1/notifications/read for one of the list's forms. */
export function readBody(all, ids) {
    if (all) {
        return { all: true };
    }

    return { ids: [...new Set(ids.map((id) => Number.parseInt(id, 10)).filter((id) => Number.isInteger(id) && id > 0))] };
}

const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content ?? '';

function markRead(body) {
    return fetch('/api/v1/notifications/read', {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', [meta('csrf-header')]: meta('csrf-token') },
        body: JSON.stringify(body),
        cache: 'no-store',
        // A click on an entry leaves the page; the request still goes.
        keepalive: true,
    });
}

export function initNotifications() {
    const root = document.querySelector('[data-notifications]');

    if (!root) {
        return;
    }

    const bell = root.querySelector('[data-bs-toggle]');
    const count = root.querySelector('[data-notification-count]');
    const panel = root.querySelector('[data-notification-panel]');

    function sync() {
        const list = panel.querySelector('[data-notification-list]');

        if (!list) {
            return;
        }

        const text = badgeText(Number(list.dataset.unread));
        count.textContent = text;
        count.hidden = text === '';
        bell.setAttribute('aria-label', list.dataset.bellLabel ?? bell.getAttribute('aria-label'));
    }

    async function load() {
        try {
            const response = await fetch(panel.dataset.url, { headers: { Accept: 'text/html' }, cache: 'no-store' });

            // The session ended: the answer is the sign-in page, not the list.
            if (response.redirected || !response.ok) {
                throw new Error(String(response.status));
            }

            panel.innerHTML = await response.text();
            sync();
        } catch {
            const failed = document.createElement('p');
            failed.className = 'px-3 py-2 m-0 small';
            failed.textContent = panel.dataset.failed;
            panel.replaceChildren(failed);
        }
    }

    root.addEventListener('show.bs.dropdown', load);

    panel.addEventListener('click', (event) => {
        const link = event.target.closest('[data-notification-link]');
        const entry = link?.closest('[data-notification].is-unread');

        if (entry) {
            markRead(readBody(false, entry.dataset.ids.split(','))).catch(() => {});
        }
    });

    panel.addEventListener('submit', async (event) => {
        const form = event.target.closest('[data-notification-read]');

        if (!form) {
            return;
        }

        event.preventDefault();
        const data = new FormData(form);

        try {
            const response = await markRead(readBody(data.get('all') === '1', data.getAll('ids[]')));

            if (!response.ok) {
                throw new Error(String(response.status));
            }
        } catch {
            form.submit();

            return;
        }

        await load();
        panel.querySelector('[data-notification-read] button, [data-notification-link]')?.focus();
    });
}
