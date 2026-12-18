// The /api/v1/playback calls (docs/API.md). The session cookie authenticates;
// unsafe methods carry the CSRF token of the page.

export class ApiError extends Error {
    constructor(status, code, detail) {
        super(detail);
        this.status = status;
        this.code = code;
    }
}

const meta = (name) => document.querySelector(`meta[name="${name}"]`).content;

async function call(method, path, body, options = {}, base = '/api/v1/playback') {
    const headers = { Accept: 'application/json' };

    if (method !== 'GET') {
        headers[meta('csrf-header')] = meta('csrf-token');
    }

    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(`${base}${path}`, {
        method,
        headers,
        body: body === undefined ? undefined : JSON.stringify(body),
        ...options,
    });

    if (response.status === 204) {
        return null;
    }

    let data = null;

    try {
        data = await response.json();
    } catch {
        // Not a problem document: reported by status alone.
    }

    if (!response.ok || data === null) {
        throw new ApiError(response.status, data?.code ?? '', data?.detail ?? '');
    }

    return data;
}

export const createSession = (body) => call('POST', '', body);
export const sessionStatus = (id) => call('GET', `/${encodeURIComponent(id)}`);
export const seekSession = (id, positionMs) => call('POST', `/${encodeURIComponent(id)}/seek`, { position_ms: positionMs });

// keepalive lets the request finish while the page is being left.
export const stopSession = (id) => call('DELETE', `/${encodeURIComponent(id)}`, undefined, { keepalive: true }).catch(() => {});

// Watching together (docs/API.md, Parties).
const party = (method, path, body, options) => call(method, path, body, options, '/api/v1/parties');
export const createParty = (fileId, positionMs) => party('POST', '', { media_file_id: fileId, position_ms: Math.max(0, Math.round(positionMs)) });
export const partyState = (code) => party('GET', `/${encodeURIComponent(code)}`);
export const changeParty = (code, playing, positionMs) => party('PUT', `/${encodeURIComponent(code)}`, { playing, position_ms: Math.max(0, Math.round(positionMs)) });
export const leaveParty = (code) => party('DELETE', `/${encodeURIComponent(code)}`, undefined, { keepalive: true }).catch(() => {});

// The phone as a remote (docs/API.md, Remote).
const remote = (method, path, body, options) => call(method, path, body, options, '/api/v1/remote');
export const registerRemote = (fileId, state) => remote('POST', '/players', { media_file_id: fileId, state });
export const reportRemote = (id, state) => remote('PUT', `/players/${encodeURIComponent(id)}`, { state });
// keepalive lets the request finish while the page is being left.
export const closeRemote = (id) => remote('DELETE', `/players/${encodeURIComponent(id)}`, undefined, { keepalive: true }).catch(() => {});
export const remotePlayers = () => remote('GET', '/players');
export const remoteCommand = (id, command, value) => remote('POST', `/players/${encodeURIComponent(id)}/commands`, value === undefined ? { command } : { command, value });

// The person's preferences (docs/API.md, Sessions and identity).
export const saveNightAudio = (on) => call('PATCH', '/me', { night_audio: on }, {}, '/api/v1').catch(() => {});
