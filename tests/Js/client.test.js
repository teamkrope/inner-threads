import assert from 'node:assert/strict';
import test from 'node:test';
import {
    createInnerThreadsClient, echoSubscribe, messageFingerprint, messagePayload, InnerThreadsError, newMessageId, safeHttpUrl,
} from '../../resources/assets/client.js';

const BASE = 'https://host.example/inner-threads/api/v1';
const json = (value, status = 200) => new Response(JSON.stringify(value), {
    status, headers: { 'Content-Type': 'application/json' },
});

test('the default transport sends JSON, credentials, query and CSRF to the configured API', async () => {
    const calls = [];
    const client = createInnerThreadsClient(BASE, {
        csrf: () => 'test-token',
        fetcher: async (url, options) => {
            calls.push([url.href, options]);
            return json({ ok: true });
        },
    });
    assert.deepEqual(await client.get('search', { q: 'hello there', omit: null }), { ok: true });
    await client.write('POST', 'conversations/direct', { user_id: '123' });
    assert.equal(calls[0][0], BASE + '/search?q=hello+there');
    assert.equal(calls[0][1].headers.get('X-CSRF-TOKEN'), null);
    assert.equal(calls[1][1].credentials, 'same-origin');
    assert.equal(calls[1][1].headers.get('X-CSRF-TOKEN'), 'test-token');
    assert.deepEqual(JSON.parse(calls[1][1].body), { user_id: '123' });
    await assert.rejects(() => client.get('https://other.example/lost'), TypeError);
    await assert.rejects(() => client.get('../outside'), TypeError);
});

test('multipart is left to the browser and path validation handles private files safely', async () => {
    const file = new File(['Hello'], 'small.txt', { type: 'text/plain', lastModified: 1 });
    const parts = { text: 'hello', mentions: ['ID-1'], mention_all: false, attachments: [file] };
    const payload = messagePayload(parts);
    assert.deepEqual(payload.entries().next().value, ['attachment_count', '1']);
    assert.equal(payload.get('mention_all'), '0');
    assert.equal(payload.get('mentions[]'), 'ID-1');
    assert.equal(await payload.get('attachments[]').text(), 'Hello');
    assert.equal(messageFingerprint(parts), messageFingerprint({ ...parts }));
    assert.match(newMessageId(), /^[0-9a-f-]{36}$/i);
    const client = createInnerThreadsClient(BASE, {
        fetcher: async (_url, options) => {
            assert.equal(options.headers.get('Content-Type'), null);
            assert.equal(options.body, payload);
            return new Response(null, { status: 204 });
        },
    });
    assert.equal(await client.write('POST', 'upload', payload), null);
    assert.equal(safeHttpUrl('javascript:example', BASE), null);
    assert.equal(safeHttpUrl('https://elsewhere.example/files/1', BASE, true), null);
    assert.equal(safeHttpUrl('/files/1', BASE, true), 'https://host.example/files/1');
});

test('validation and expired-session failures surface with their HTTP status', async () => {
    const client = createInnerThreadsClient(BASE, { fetcher: async () => json({ errors: { text: ['Enter a message.'] } }, 422) });
    await assert.rejects(() => client.write('POST', 'send', {}), error => {
        assert.ok(error instanceof InnerThreadsError);
        assert.equal(error.message, 'Enter a message.');
        assert.equal(error.status, 422);
        return true;
    });
    const session = createInnerThreadsClient(BASE, { fetcher: async () => new Response('<html>Login</html>') });
    await assert.rejects(() => session.get('bootstrap'), error => error.status === 401);
});

test('voice recordings use the dedicated multipart field and participate in retry identity', () => {
    const voice = new File(['OggS'], 'voice.ogg', { type: 'audio/ogg', lastModified: 123 });
    const parts = {
        voice_message: voice, attachments: [], voice_duration_ms: 100, voice_waveform: [10, 0, 75],
        reply_to_id: 42, client_id: newMessageId(),
    };
    const data = messagePayload(parts);
    assert.equal(data.get('voice_message'), voice);
    assert.equal(data.get('reply_to_id'), '42');
    assert.equal(data.has('attachments[]'), false);
    assert.equal(data.has('attachment_count'), false);
    assert.equal(data.get('client_id'), parts.client_id);
    assert.equal(data.get('voice_duration_ms'), '100');
    assert.deepEqual(data.getAll('voice_waveform[]'), ['10', '0', '75']);
    assert.equal(messageFingerprint(parts), messageFingerprint({ ...parts }));
    assert.notEqual(messageFingerprint(parts), messageFingerprint({ ...parts, voice_message: undefined }));
    assert.notEqual(messageFingerprint(parts), messageFingerprint({ ...parts, voice_waveform: [] }));
});

test('one Echo subscription supports two widgets and leaves after the last one unmounts', () => {
    const listeners = new Set();
    const status = [];
    const callbacks = {};
    let channelCount = 0;
    let left = 0;
    const echo = {
        private() {
            channelCount++;
            return {
                listen: (event, listener) => { assert.equal(event, '.signal'); listeners.add(listener); },
                stopListening: (_event, listener) => listeners.delete(listener),
                subscribed: callback => { callbacks.connected = callback; },
                error: callback => { callbacks.error = callback; },
            };
        },
        leave: () => left++,
    };
    const subscribe = echoSubscribe(echo);
    const options = { channel: 'channel', event: 'signal', onStatus: ready => status.push(ready) };
    const leaveA = subscribe({ ...options, onSignal: () => {}, onStatus: ready => status.push(ready) });
    const leaveB = subscribe({ ...options, onSignal: () => {}, onStatus: ready => status.push(ready) });
    callbacks.connected();
    assert.equal(channelCount, 1);
    assert.equal(listeners.size, 2);
    assert.deepEqual(status, [false, false, true, true]);
    leaveA();
    assert.equal(listeners.size, 1);
    assert.equal(left, 0);
    leaveB();
    assert.equal(left, 1);
});
