// The list of servers of this browser: a name and an address each, nothing else. No token, cookie,
// email or credential is ever stored (docs/UI-UX.md, "Servers"). Pure functions, no DOM.

export const STORAGE_KEY = 'pms.servers.v1';
export const NAME_MAX = 60;

/** Names a person can type for a server on a home network. */
function isLocalName(host) {
    if (host === 'localhost' || host.endsWith('.localhost') || host.endsWith('.local') || host.endsWith('.lan')
        || host.endsWith('.home.arpa') || host.endsWith('.internal')) {
        return true;
    }

    // A single label such as "mediabox".
    if (!host.includes('.') && !host.includes(':')) {
        return true;
    }

    const v4 = host.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);

    if (v4) {
        const [a, b] = [Number(v4[1]), Number(v4[2])];

        return a === 10 || a === 127 || (a === 192 && b === 168) || (a === 172 && b >= 16 && b <= 31) || (a === 169 && b === 254);
    }

    if (host.startsWith('[')) {
        const v6 = host.slice(1, -1).toLowerCase();

        return v6 === '::1' || v6.startsWith('fc') || v6.startsWith('fd') || v6.startsWith('fe80');
    }

    return false;
}

/**
 * @returns {{ok: true, origin: string, plainHttp: boolean} | {ok: false, reason: string}}
 *   reason: url, scheme, credentials, path, query, fragment, insecure
 */
export function parseServerUrl(input) {
    const raw = String(input ?? '').trim();
    let url;

    if (raw === '' || raw.length > 255) {
        return { ok: false, reason: 'url' };
    }

    try {
        url = new URL(raw);
    } catch {
        return { ok: false, reason: 'url' };
    }

    if (url.protocol !== 'https:' && url.protocol !== 'http:') {
        return { ok: false, reason: 'scheme' };
    }

    if (url.username !== '' || url.password !== '' || /^[a-z]+:\/\/[^/?#]*@/i.test(raw)) {
        return { ok: false, reason: 'credentials' };
    }

    if (url.pathname !== '/' && url.pathname !== '') {
        return { ok: false, reason: 'path' };
    }

    if (url.search !== '' || raw.includes('?')) {
        return { ok: false, reason: 'query' };
    }

    if (url.hash !== '' || raw.includes('#')) {
        return { ok: false, reason: 'fragment' };
    }

    if (url.protocol === 'http:' && !isLocalName(url.hostname)) {
        return { ok: false, reason: 'insecure' };
    }

    return { ok: true, origin: url.origin, plainHttp: url.protocol === 'http:' };
}

export function cleanName(input) {
    const name = String(input ?? '').trim();

    // eslint-disable-next-line no-control-regex
    if (name === '' || name.length > NAME_MAX || /[\u0000-\u001f\u007f]/.test(name)) {
        return null;
    }

    return name;
}

/** Entries read back from storage, each checked again; at most one is selected. */
export function sanitize(value) {
    if (!Array.isArray(value)) {
        return [];
    }

    const seen = new Set();
    const list = [];

    for (const item of value) {
        const name = cleanName(item?.name);
        const parsed = parseServerUrl(item?.url);

        if (name === null || !parsed.ok || seen.has(parsed.origin)) {
            continue;
        }

        seen.add(parsed.origin);
        list.push({ name, url: parsed.origin, selected: item.selected === true });
    }

    let found = false;

    for (const entry of list) {
        if (entry.selected && found) {
            entry.selected = false;
        }

        found = found || entry.selected;
    }

    return list;
}

export function load(storage) {
    try {
        return sanitize(JSON.parse(storage.getItem(STORAGE_KEY) ?? '[]'));
    } catch {
        return [];
    }
}

/** @returns {boolean} false when the browser refuses to store */
export function save(storage, list) {
    try {
        storage.setItem(STORAGE_KEY, JSON.stringify(list.map(({ name, url, selected }) => ({ name, url, selected }))));

        return true;
    } catch {
        return false;
    }
}

/** The server this page came from is always in the list and is the selected one. */
export function ensureCurrent(list, origin, serverName) {
    const parsed = parseServerUrl(origin);

    if (!parsed.ok) {
        return list;
    }

    const next = list.map((entry) => ({ ...entry, selected: entry.url === parsed.origin }));

    if (!next.some((entry) => entry.url === parsed.origin)) {
        next.push({ name: cleanName(serverName) ?? parsed.origin, url: parsed.origin, selected: true });
    }

    return next;
}

/** @returns {{ok: true, list: object[]} | {ok: false, reason: string}} */
export function add(list, name, url) {
    const cleaned = cleanName(name);
    const parsed = parseServerUrl(url);

    if (cleaned === null) {
        return { ok: false, reason: 'name' };
    }

    if (!parsed.ok) {
        return parsed;
    }

    if (list.some((entry) => entry.url === parsed.origin)) {
        return { ok: false, reason: 'duplicate' };
    }

    return { ok: true, list: [...list, { name: cleaned, url: parsed.origin, selected: false }] };
}

export function rename(list, origin, name) {
    const cleaned = cleanName(name);

    if (cleaned === null) {
        return { ok: false, reason: 'name' };
    }

    return { ok: true, list: list.map((entry) => (entry.url === origin ? { ...entry, name: cleaned } : entry)) };
}

export function remove(list, origin) {
    return list.filter((entry) => entry.url !== origin);
}

export function select(list, origin) {
    return list.map((entry) => ({ ...entry, selected: entry.url === origin }));
}
