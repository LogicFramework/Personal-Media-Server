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

async function call(method, path, body, options = {}) {
    const headers = { Accept: 'application/json' };

    if (method !== 'GET') {
        headers[meta('csrf-header')] = meta('csrf-token');
    }

    if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(`/api/v1/playback${path}`, {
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
