/**
 * The update panel of the About page and of Administration → Updates.
 *
 * As soon as the page opens it asks GitHub for the latest version (unless the administrator
 * switched the checks off), and shows that it is asking. "Check for updates" does the same without
 * leaving the page. While an update runs the panel asks the server every five seconds how it goes;
 * while the server restarts it says so, and when the update is over it shows the result. Each
 * answer is the panel itself, drawn by the server (admin/update/check, admin/update/panel).
 */
const POLL = 5000;

export function initUpdatePanel() {
    // The public demo asks nothing by itself; a pressed button is answered by the server.
    if (document.body.dataset.demo !== undefined) {
        return;
    }

    const panel = document.querySelector('[data-update-panel]');

    if (panel) {
        start(panel);
    }
}

function start(panel) {
    const form = panel.querySelector('form[data-update-check]');

    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        check(panel, form);
    });

    if (panel.dataset.busy === '1') {
        setTimeout(() => follow(panel), POLL);
    } else if (panel.dataset.autoCheck === '1' && form) {
        check(panel, form);
    }
}

/** Asks GitHub through the server and puts the answer in place of the panel. */
async function check(panel, form) {
    const checking = panel.querySelector('[data-update-checking]');
    const button = form.querySelector('button[type="submit"]');

    checking?.removeAttribute('hidden');
    button?.setAttribute('disabled', '');
    button?.setAttribute('aria-busy', 'true');

    try {
        const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Update-Panel': '1' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        replace(panel, await response.text());
    } catch {
        checking?.setAttribute('hidden', '');
        button?.removeAttribute('disabled');
        button?.removeAttribute('aria-busy');
        say(panel, panel.dataset.labelFailed);
    }
}

/** While an update runs: the panel again every few seconds, also through the restart. */
async function follow(panel) {
    try {
        const response = await fetch(`/admin/update/panel?back=${encodeURIComponent(panel.dataset.back ?? 'admin')}`, {
            headers: { 'X-Update-Panel': '1' },
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'manual',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        replace(panel, await response.text());
    } catch {
        // The server is down for the restart, or not answering yet.
        const working = panel.querySelector('[data-update-working]');

        if (working && panel.dataset.labelRestarting) {
            working.textContent = panel.dataset.labelRestarting;
        }

        setTimeout(() => follow(panel), POLL);
    }
}

function replace(panel, html) {
    const holder = document.createElement('div');

    holder.innerHTML = html.trim();

    const fresh = holder.querySelector('[data-update-panel]');

    if (!fresh) {
        throw new Error('No panel in the answer.');
    }

    // A check that was asked for here does not ask again.
    fresh.dataset.autoCheck = '0';
    panel.replaceWith(fresh);
    start(fresh);
}

function say(panel, text) {
    if (!text) {
        return;
    }

    let note = panel.querySelector('[data-update-note]');

    if (!note) {
        note = document.createElement('p');
        note.className = 'small text-danger mt-2 mb-0';
        note.setAttribute('role', 'alert');
        note.dataset.updateNote = '';
        panel.append(note);
    }

    note.textContent = text;
}
