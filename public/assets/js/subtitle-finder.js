// "Find subtitles" for one file (docs/UI-UX.md, Subtitles from the internet).
// The server searches in a background job; this script asks and waits.
// A subtitle that was added is announced with a `pms:subtitle-added` event on the
// element: detail is the subtitle as /api/v1/playback lists it.

const POLL_MS = 1500;
const POLL_LIMIT = 60;

const meta = (name) => document.querySelector(`meta[name="${name}"]`)?.content ?? '';
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function call(method, path, body) {
    const headers = { Accept: 'application/json' };

    if (method !== 'GET') {
        headers[meta('csrf-header')] = meta('csrf-token');
    }

    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(`/api/v1${path}`, {
        method,
        headers,
        body: body === undefined ? undefined : JSON.stringify(body),
        cache: 'no-store',
    });
    let data = null;

    try {
        data = await response.json();
    } catch {
        // Reported by status alone.
    }

    if (!response.ok || data === null) {
        const error = new Error(data?.detail ?? '');
        error.code = data?.code ?? '';
        throw error;
    }

    return data;
}

export function initFinder(root) {
    const strings = JSON.parse(root.dataset.strings);
    const file = Number(root.dataset.file);
    const locale = document.documentElement.lang || 'en';
    const open = root.querySelector('[data-finder-open]');
    const panel = root.querySelector('[data-finder-panel]');
    const status = root.querySelector('[data-finder-status]');
    const list = root.querySelector('[data-finder-results]');
    const retry = root.querySelector('[data-finder-retry]');
    const profile = root.querySelector('[data-finder-profile]');

    let language = null;
    let busy = false;
    let run = 0;

    const languageName = (code) => {
        try {
            return new Intl.DisplayNames([locale], { type: 'language' }).of(code) ?? code;
        } catch {
            return code;
        }
    };

    const say = (text, { again = false, profileLink = false } = {}) => {
        status.textContent = text;
        retry.hidden = !again;
        profile.hidden = !profileLink;
    };

    const show = (visible) => {
        panel.hidden = !visible;
        open.setAttribute('aria-expanded', String(visible));
    };

    const failure = (error) => {
        list.replaceChildren();

        if (error.code === 'language_required') {
            say(strings.needsLanguage, { profileLink: true });
        } else if (error.code === 'not_configured') {
            say(strings.notConfigured);
        } else {
            say(error.message || strings.failed, { again: true });
        }
    };

    function render(state) {
        list.replaceChildren(...state.results.map((result) => {
            const item = document.createElement('li');
            item.className = 'd-flex align-items-center gap-2 py-1';

            const label = document.createElement('span');
            label.className = 'small text-break flex-grow-1';
            label.dir = 'auto';
            label.textContent = result.release || languageName(state.language);

            if (result.hearing_impaired) {
                const badge = document.createElement('span');
                badge.className = 'badge text-bg-secondary ms-1';
                badge.textContent = strings.hearing;
                label.append(' ', badge);
            }

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-primary btn-sm';
            button.textContent = strings.use;
            button.addEventListener('click', () => choose(result.id, button));

            item.append(label, button);

            return item;
        }));
    }

    // Waits for a pending search; returns the state it ended in.
    async function settle(state, token) {
        for (let i = 0; state.status === 'pending' && i < POLL_LIMIT; i++) {
            await sleep(POLL_MS);

            if (token !== run) {
                return null;
            }

            state = await call('GET', `/files/${file}/subtitle-search`);
        }

        return state;
    }

    async function search(force) {
        if (busy) {
            return;
        }

        busy = true;
        const token = ++run;
        list.replaceChildren();
        say(strings.searching);

        try {
            let state = await call('GET', `/files/${file}/subtitle-search`);
            language = state.language;

            if (!state.configured) {
                say(strings.notConfigured);
                return;
            }

            if (state.status === 'idle' || state.status === 'failed') {
                state = await call('POST', `/files/${file}/subtitle-search`, { retry: force });
            }

            state = await settle(state, token);

            if (state === null) {
                return;
            }

            if (state.status === 'failed') {
                say(strings.errors[state.error] ?? strings.failed, { again: true });
            } else if (state.status !== 'ready' || state.results.length === 0) {
                say(strings.none.replace('{0}', languageName(state.language)), { again: state.status !== 'ready' });
            } else {
                say(strings.heading.replace('{0}', languageName(state.language)));
                render(state);
            }
        } catch (error) {
            failure(error);
        } finally {
            busy = false;
        }
    }

    async function choose(id, button) {
        for (const other of list.querySelectorAll('button')) {
            other.disabled = true;
        }

        say(strings.getting);

        try {
            let download = await call('POST', `/files/${file}/subtitle-downloads`, { result: id });

            for (let i = 0; download.status === 'queued' && i < POLL_LIMIT; i++) {
                await sleep(POLL_MS);
                download = await call('GET', `/subtitle-downloads/${download.id}`);
            }

            if (download.status !== 'ready' || !download.subtitle) {
                say(strings.errors[download.error] ?? strings.failed, { again: false });

                for (const other of list.querySelectorAll('button')) {
                    other.disabled = false;
                }

                return;
            }

            say(strings.added);
            list.replaceChildren();
            root.dispatchEvent(new CustomEvent('pms:subtitle-added', { bubbles: true, detail: download.subtitle }));
        } catch (error) {
            failure(error);
        }
    }

    open.addEventListener('click', () => {
        const visible = panel.hidden;
        show(visible);

        if (visible && list.children.length === 0 && !busy) {
            search(false);
        }
    });
    retry.addEventListener('click', () => search(true));

    // On its own: only for a profile with a language, and while the file has no subtitle in it.
    async function automatic() {
        try {
            const state = await call('GET', `/files/${file}/subtitle-search`);
            language = state.language;

            if (!state.configured || state.has_subtitle) {
                return;
            }

            show(true);
            await search(false);
        } catch {
            // No language chosen or no access: the button still works and says why.
        }
    }

    if (root.dataset.auto === '1') {
        automatic();
    }

    return { search };
}

export function initFinders(scope = document) {
    for (const root of scope.querySelectorAll('[data-finder]')) {
        if (!root.dataset.ready) {
            root.dataset.ready = '1';
            initFinder(root);
        }
    }
}
