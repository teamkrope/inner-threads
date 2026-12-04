export class InnerThreadsError extends Error {
    constructor(status, payload) {
        const errors = payload?.errors ?? {};
        super(Object.values(errors).flat()[0] ?? payload?.message ?? '');
        this.name = 'InnerThreadsError';
        this.status = status;
        this.errors = errors;
    }
}

export function safeHttpUrl(value, base, sameOrigin = false) {
    if (typeof value !== 'string' || !value.trim()) return null;

    try {
        const url = new URL(value, base);
        if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password) return null;
        if (sameOrigin && new URL(base).origin !== url.origin) return null;
        return url.href;
    } catch {
        return null;
    }
}

export function attachmentUrl(file, key, base) {
    const value = file[key];
    // A File instance and its object URL are created in this browser, never read from JSON.
    if (file.localFile instanceof Blob && typeof value === 'string' && value.startsWith('blob:')) return value;
    return safeHttpUrl(value, base, true);
}

export function createInnerThreadsClient(api, {
    base = globalThis.document?.baseURI,
    credentials = 'same-origin',
    csrf = () => globalThis.document?.querySelector('meta[name="csrf-token"]')?.content,
    fetcher = globalThis.fetch?.bind(globalThis),
    headers: extraHeaders,
} = {}) {
    const baseUrl = safeHttpUrl(api, base);
    if (!baseUrl || !fetcher) throw new TypeError('Inner Threads requires an HTTP API URL and a fetch implementation.');

    async function request(path, { method = 'GET', params, data, signal } = {}) {
        const url = new URL(path.replace(/^\/+/, ''), baseUrl.replace(/\/$/, '') + '/');
        const apiUrl = new URL(baseUrl);
        if (url.origin !== apiUrl.origin || !url.pathname.startsWith(apiUrl.pathname.replace(/\/$/, '') + '/')) {
            throw new TypeError('Inner Threads request must stay within the configured API URL.');
        }
        for (const [key, value] of Object.entries(params ?? {})) {
            if (value !== null && value !== undefined) url.searchParams.set(key, value);
        }

        const requestHeaders = new Headers(typeof extraHeaders === 'function' ? extraHeaders() : extraHeaders);
        requestHeaders.set('Accept', 'application/json');
        if (method !== 'GET') {
            const token = typeof csrf === 'function' ? csrf() : csrf;
            if (token) requestHeaders.set('X-CSRF-TOKEN', token);
        }

        const multipart = typeof FormData !== 'undefined' && data instanceof FormData;
        if (data != null && !multipart) requestHeaders.set('Content-Type', 'application/json');
        const response = await fetcher(url, {
            method,
            credentials,
            signal,
            headers: requestHeaders,
            body: data == null || multipart ? data : JSON.stringify(data),
        });
        if (response.status === 204) return null;

        const body = response.headers.get('content-type')?.includes('application/json')
            ? await response.json() : null;
        if (!response.ok || body === null) throw new InnerThreadsError(response.ok ? 401 : response.status, body);
        return body;
    }

    return {
        base: baseUrl,
        get: (path, params, signal) => request(path, { params, signal }),
        write: (method, path, data, signal) => request(path, { method, data, signal }),
    };
}

export function messageFingerprint(parts) {
    const fileKey = file => [file.name, file.size, file.type, file.lastModified];
    return JSON.stringify([
        parts.text, parts.reply_to_id, parts.mentions, parts.mention_all, parts.link_preview_url,
        (parts.attachments ?? []).map(fileKey),
        parts.voice_message ? [fileKey(parts.voice_message), parts.voice_duration_ms, parts.voice_waveform] : null,
    ]);
}

export function messagePayload(parts) {
    if (!parts.attachments?.length && !parts.voice_message) {
        const { attachments, ...data } = parts;
        return data;
    }

    const payload = new FormData();
    if (parts.attachments?.length) payload.append('attachment_count', parts.attachments.length);
    for (const [key, value] of Object.entries(parts)) {
        if (Array.isArray(value)) {
            for (const item of value) payload.append(key + '[]', item);
        } else if (value !== null && value !== undefined) {
            payload.append(key, typeof value === 'boolean' ? Number(value) : value);
        }
    }
    return payload;
}

export function newMessageId() {
    if (globalThis.crypto.randomUUID) return globalThis.crypto.randomUUID();

    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    const hex = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}

const subscriptions = new WeakMap();

export function echoSubscribe(echo) {
    return ({ channel, event, onSignal, onStatus }) => {
        let channels = subscriptions.get(echo);
        if (!channels) {
            channels = new Map();
            subscriptions.set(echo, channels);
        }

        let connection = channels.get(channel);
        if (!connection) {
            const subscription = echo.private(channel);
            connection = { subscription, statuses: new Set(), ready: false };
            channels.set(channel, connection);
            const status = ready => {
                connection.ready = ready;
                for (const listener of connection.statuses) listener(ready);
            };
            subscription.subscribed?.(() => status(true));
            subscription.error?.(() => status(false));
        }

        connection.statuses.add(onStatus);
        connection.subscription.listen('.' + event, onSignal);
        onStatus(connection.ready);

        return () => {
            connection.statuses.delete(onStatus);
            connection.subscription.stopListening?.('.' + event, onSignal);
            if (!connection.statuses.size) {
                echo.leave(channel);
                channels.delete(channel);
            }
        };
    };
}
