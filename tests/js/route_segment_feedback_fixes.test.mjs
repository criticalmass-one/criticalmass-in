// Nachbesserungen an der Rueckmeldung beim Routing: Abbruchsignal bis zu fetch,
// Teilausfall eines Aufrufs, Beschriftung des Speichern-Knopfs. Aufruf:
//   npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';

const ROOT = new URL('../../assets/lib/', import.meta.url).href;
const { SegmentQueue, PHASE_IDLE, PHASE_WORKING, PHASE_FAILED, SEGMENT_FAILED, SEGMENT_NO_ROUTE, UNANSWERED } = await import(ROOT + 'route_segment_queue.js');
const { segmentRequester } = await import(ROOT + 'route_segment_request.js');
const { routingNotice, saveButton, ACTION_RETRY, SAVE_LABEL, SAVE_ANYWAY_LABEL } = await import(ROOT + 'route_routing_notice.js');

const course = (from, to) => [[from[0], from[1], 10], [(from[0] + to[0]) / 2, (from[1] + to[1]) / 2 + 0.001, 12], [to[0], to[1], 14]];
const seg = (id) => ({ id, from: [53.5 + id / 100, 10], to: [53.5 + id / 100, 10.01] });

function setup(segments, request, extra = {}) {
    const state = { open: segments.slice(), waits: [], asked: [] };
    const queue = new SegmentQueue({
        pending: () => state.open,
        resolve: (id) => {
            const k = state.open.findIndex((s) => s.id === id);
            if (-1 === k) {
                return false;
            }
            state.open.splice(k, 1);

            return true;
        },
        request: (batch, signal) => {
            state.asked.push(batch.segments.length);

            return request(batch, signal, state.asked.length);
        },
        wait: async (ms) => {
            state.waits.push(ms);
        },
        ...extra,
    });

    return { queue, state };
}

// Eine Uhr, die nur auf Zuruf ablaeuft.
function manualTimer() {
    const pending = new Set();

    return {
        timer: { set: (callback) => { pending.add(callback); return callback; }, clear: (handle) => pending.delete(handle) },
        expire: () => [...pending].forEach((callback) => { pending.delete(callback); callback(); }),
    };
}

// fetch, das erst mit dem Abbruchsignal endet — wie eine haengende Verbindung.
function hangingFetch(seen) {
    return (url, options) => new Promise((resolve, reject) => {
        seen.push(options);

        if (options.signal) {
            options.signal.addEventListener('abort', () => reject(new Error('aborted')));
        }
    });
}

const response = (status, body, headers = {}, redirected = false) => ({
    status,
    redirected,
    headers: { get: (name) => headers[name] ?? null },
    json: async () => body,
});

const tick = () => new Promise((resolve) => setImmediate(resolve));

test('the deadline aborts the HTTP request itself, not only the wait for it', async () => {
    const seen = [];
    const clock = manualTimer();
    const request = segmentRequester({ fetch: hangingFetch(seen), url: '/abschnitt', csrf: 't', decode: () => [] });
    const { queue } = setup([seg(1)], request, { timer: clock.timer });

    const run = queue.kick();
    await tick();
    assert.equal(seen.length, 1);
    assert.ok(seen[0].signal instanceof AbortSignal, 'fetch bekommt das Signal der Warteschlange');
    assert.equal(seen[0].signal.aborted, false);

    clock.expire();
    await run;
    assert.equal(seen[0].signal.aborted, true, 'nach der Frist ist die Anfrage abgebrochen');
    assert.equal(queue.status().phase, PHASE_FAILED);
    assert.equal(seen.length, 1, 'nach abgelaufener Frist kein zweiter Aufruf von selbst');
});

test('stop() aborts the HTTP request (leaving the page, saving)', async () => {
    const seen = [];
    const clock = manualTimer();
    const request = segmentRequester({ fetch: hangingFetch(seen), url: '/abschnitt', csrf: 't', decode: () => [] });
    const { queue } = setup([seg(1)], request, { timer: clock.timer });

    const run = queue.kick();
    await tick();
    queue.stop();
    await run;
    assert.equal(seen[0].signal.aborted, true);
});

test('the requester sends the batch as JSON with the token and never puts it into the address', async () => {
    const seen = [];
    const request = segmentRequester({
        fetch: async (url, options) => {
            seen.push({ url, options });

            return response(200, { segments: [] });
        },
        url: '/abschnitt',
        csrf: 'geheim',
        decode: () => [],
    });
    const batch = { profile: 'trekking', preference: 'balanced', segments: [{ from: [53.5, 10], to: [53.6, 10.1] }] };

    await request(batch, undefined);
    assert.equal(seen[0].url, '/abschnitt');
    assert.equal(seen[0].options.method, 'POST');
    assert.equal(seen[0].options.headers['X-CSRF-Token'], 'geheim');
    assert.deepEqual(JSON.parse(seen[0].options.body), batch);
});

test('the requester reads a way, no way and a failed segment apart', async () => {
    const request = segmentRequester({
        fetch: async () => response(200, { segments: [
            { polyline: 'abc', elevations: [10, 12] },
            null,
            { failed: true },
            { polyline: 'abc', elevations: [10] },
            { failed: 'ja' },
        ] }),
        url: '/abschnitt',
        csrf: 't',
        decode: () => [[53.5, 10], [53.6, 10.1]],
    });

    const answer = await request({ segments: [] });
    assert.equal(answer.status, 200);
    assert.deepEqual(answer.segments[0], [[53.5, 10, 10], [53.6, 10.1, 12]]);
    assert.equal(answer.segments[1], null);
    assert.equal(answer.segments[2], UNANSWERED);
    // Hoehen, die nicht zu den Punkten passen, fallen weg.
    assert.deepEqual(answer.segments[3], [[53.5, 10, null], [53.6, 10.1, null]]);
    // Nur ein echtes true ist ein Ausfall.
    assert.equal(answer.segments[4], null);
});

test('the requester reports status, Retry-After and a redirect to the login', async () => {
    const make = (answer) => segmentRequester({ fetch: async () => answer, url: '/abschnitt', csrf: 't', decode: () => [] });

    assert.deepEqual(await make(response(429, null, { 'Retry-After': '7' }))({}), { status: 429, retryAfter: 7 });
    assert.equal((await make(response(503, null))({})).status, 503);
    assert.deepEqual(await make(response(200, '<html>', {}, true))({}), { status: 401 });
});

test('a segment the service failed for is asked again and is not "no way"', async () => {
    const { queue, state } = setup([seg(1), seg(2), seg(3)], async (batch, signal, call) => ({
        status: 200,
        // Beim ersten Aufruf faellt der mittlere Abschnitt aus, danach kommt er an.
        segments: batch.segments.map(({ from, to }, index) => (1 === call && 1 === index ? UNANSWERED : course(from, to))),
    }));

    await queue.kick();
    assert.deepEqual(state.asked, [3, 1], 'der zweite Aufruf fragt nur den ausgefallenen Abschnitt');
    assert.deepEqual(state.waits, [1500]);
    assert.equal(state.open.length, 0);
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.equal(queue.status().none, 0);
});

test('while a failed segment waits for its next try the queue is working', async () => {
    let release;
    const { queue } = setup([seg(1), seg(2)], async (batch) => ({ status: 200, segments: batch.segments.map(({ from, to }, index) => (0 === index ? UNANSWERED : course(from, to))) }), {
        wait: () => new Promise((resolve) => { release = resolve; }),
    });

    const run = queue.kick();
    await tick();
    assert.equal(queue.status().phase, PHASE_WORKING);
    assert.equal(routingNotice(queue.status()).busy, true);
    queue.stop();
    release();
    await run;
});

test('a segment that keeps failing ends in "failed" with a retry, never in "no way"', async () => {
    const { queue, state } = setup([seg(1), seg(2)], async (batch) => ({
        status: 200,
        segments: batch.segments.map(({ from, to }) => (from[0] === seg(1).from[0] ? UNANSWERED : course(from, to))),
    }));

    await queue.kick();
    assert.deepEqual(state.asked, [2, 1, 1], 'zwei weitere Versuche, dann Schluss');
    assert.deepEqual(state.waits, [1500, 4000]);

    const status = queue.status();
    assert.equal(status.phase, PHASE_FAILED);
    assert.equal(status.none, 0);
    assert.deepEqual([...status.states.entries()], [[1, SEGMENT_FAILED]]);
    assert.deepEqual(routingNotice(status), { busy: false, text: 'Routing antwortet nicht', action: ACTION_RETRY });

    // Danach je Anstoss genau ein Versuch.
    await queue.kick();
    assert.deepEqual(state.asked, [2, 1, 1, 1]);
    assert.equal(queue.status().phase, PHASE_FAILED);
    await queue.retry();
    assert.deepEqual(state.asked, [2, 1, 1, 1, 1]);
});

test('"no way" next to a failed segment stays "no way" and is not asked again', async () => {
    const { queue, state } = setup([seg(1), seg(2)], async (batch) => ({
        status: 200,
        segments: batch.segments.map(({ from }) => (from[0] === seg(1).from[0] ? null : UNANSWERED)),
    }));

    await queue.kick();
    assert.deepEqual(state.asked, [2, 1, 1]);

    const status = queue.status();
    assert.equal(status.phase, PHASE_FAILED);
    assert.equal(status.states.get(1), SEGMENT_NO_ROUTE);
    assert.equal(status.states.get(2), SEGMENT_FAILED);
});

test('after a partial failure a later full success ends the one-try mode', async () => {
    let failing = true;
    const { queue, state } = setup([seg(1)], async (batch) => ({ status: 200, segments: batch.segments.map(({ from, to }) => (failing ? UNANSWERED : course(from, to))) }));

    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);
    failing = false;
    await queue.retry();
    assert.equal(queue.status().phase, PHASE_IDLE);

    // Wieder mit vollem Wiederholungsvorrat.
    failing = true;
    state.open.push(seg(5));
    state.waits.length = 0;
    await queue.kick();
    assert.deepEqual(state.waits, [1500, 4000]);
});

test('the save button says "anyway" only while something is still open', () => {
    assert.deepEqual(saveButton({ held: false, open: 0 }), { held: false, label: SAVE_LABEL });
    assert.deepEqual(saveButton({ held: false, open: 2 }), { held: false, label: SAVE_LABEL });
    assert.deepEqual(saveButton({ held: true, open: 2 }), { held: true, label: SAVE_ANYWAY_LABEL });
    // Die Warteschlange hat nach dem Anhalten doch noch alles gerechnet.
    assert.deepEqual(saveButton({ held: true, open: 0 }), { held: false, label: SAVE_LABEL });
    assert.equal(SAVE_LABEL, 'Speichern');
    assert.equal(SAVE_ANYWAY_LABEL, 'Trotzdem speichern');
});
