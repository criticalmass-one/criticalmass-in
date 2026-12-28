// Rechenzeit des Dienstes abgelaufen: Der Abschnitt wird geparkt, als Ausfall
// gezeigt und nicht von selbst erneut gefragt. Aufruf:
//   npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';

const ROOT = new URL('../../assets/lib/', import.meta.url).href;
const { SegmentQueue, PHASE_IDLE, PHASE_WORKING, PHASE_FAILED, SEGMENT_WORKING, SEGMENT_FAILED, UNANSWERED, OUT_OF_TIME } = await import(ROOT + 'route_segment_queue.js');
const { segmentRequester } = await import(ROOT + 'route_segment_request.js');
const { routingNotice, ACTION_RETRY } = await import(ROOT + 'route_routing_notice.js');

const course = (from, to) => [[from[0], from[1], 10], [(from[0] + to[0]) / 2, (from[1] + to[1]) / 2 + 0.001, 12], [to[0], to[1], 14]];
const seg = (id) => ({ id, from: [53.5 + id / 100, 10], to: [53.5 + id / 100, 10.01] });
// Woran ein Abschnitt in einem Aufruf zu erkennen ist.
const name = ({ from }) => from[0].toFixed(2);

function setup(segments, answer, extra = {}) {
    const state = { open: segments.slice(), asked: [], waits: [], profile: 'trekking', preference: 'balanced' };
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
        request: async (batch) => {
            state.asked.push(batch.segments.map(name));

            return answer(batch, state.asked.length);
        },
        wait: async (ms) => {
            state.waits.push(ms);
        },
        profile: () => state.profile,
        preference: () => state.preference,
        ...extra,
    });

    return { queue, state };
}

// Der erste Abschnitt (id 1) laeuft immer in die Rechenzeit, alle anderen bekommen einen Weg.
const firstOutOfTime = (batch) => ({
    status: 200,
    segments: batch.segments.map((segment) => (name(seg(1)) === name(segment) ? OUT_OF_TIME : course(segment.from, segment.to))),
});

test('a segment that ran out of time is parked: one request, no waiting, shown as failed', async () => {
    const { queue, state } = setup([seg(1)], firstOutOfTime);
    await queue.kick();

    assert.equal(state.asked.length, 1);
    assert.deepEqual(state.waits, []);

    const status = queue.status();
    assert.equal(status.phase, PHASE_FAILED);
    assert.equal(status.none, 0);
    assert.deepEqual([...status.states.values()], [SEGMENT_FAILED]);
    // Die Phase der Warteschlange selbst ist ruhig: Es laeuft nichts.
    assert.equal(queue.phase, PHASE_IDLE);
    assert.equal(queue.noRoute.size, 0);

    const notice = routingNotice(status);
    assert.equal(notice.text, 'Routing antwortet nicht');
    assert.equal(notice.action, ACTION_RETRY);
});

test('the other segments of the same call and of later calls are routed', async () => {
    const { queue, state } = setup([seg(1), seg(2), seg(3)], firstOutOfTime, { batchSize: 2 });
    await queue.kick();

    assert.deepEqual(state.asked, [[name(seg(1)), name(seg(2))], [name(seg(3))]]);
    assert.deepEqual(state.open.map(({ id }) => id), [1]);
    assert.deepEqual(state.waits, []);
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('kick() does not ask a parked segment again, retry() asks exactly once', async () => {
    const { queue, state } = setup([seg(1)], firstOutOfTime);
    await queue.kick();
    await queue.kick();
    await queue.kick();
    assert.equal(state.asked.length, 1);

    await queue.retry();
    assert.equal(state.asked.length, 2);
    assert.deepEqual(state.waits, []);
    assert.equal(queue.status().phase, PHASE_FAILED);

    await queue.kick();
    assert.equal(state.asked.length, 2);
});

test('a change elsewhere routes the new segment without the parked one', async () => {
    const { queue, state } = setup([seg(1)], firstOutOfTime);
    await queue.kick();

    state.open.push(seg(4));
    await queue.kick();

    assert.deepEqual(state.asked, [[name(seg(1))], [name(seg(4))]]);
    assert.deepEqual(state.open.map(({ id }) => id), [1]);
});

test('another profile or preference is another calculation and is asked again', async () => {
    const { queue, state } = setup([seg(1)], firstOutOfTime);
    await queue.kick();

    state.profile = 'gravel';
    assert.equal(queue.status().phase, PHASE_IDLE);
    await queue.kick();
    assert.equal(state.asked.length, 2);

    state.preference = 'flat';
    await queue.kick();
    assert.equal(state.asked.length, 3);

    // Zurueck beim ersten Stand: gemerkt, keine neue Frage.
    state.profile = 'trekking';
    state.preference = 'balanced';
    await queue.kick();
    assert.equal(state.asked.length, 3);
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('while other segments are being routed the phase is working and the parked one shows as failed', async () => {
    let release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    const { queue, state } = setup([seg(1)], async (batch, call) => {
        if (2 === call) {
            await gate;
        }

        return firstOutOfTime(batch);
    });
    await queue.kick();

    state.open.push(seg(5));
    const run = queue.kick();
    await new Promise((resolve) => setImmediate(resolve));

    const status = queue.status();
    assert.equal(status.phase, PHASE_WORKING);
    assert.equal(status.states.get(1), SEGMENT_FAILED);
    assert.equal(status.states.get(5), SEGMENT_WORKING);

    release();
    await run;
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('in one call with an unanswered segment only that one gets the two retries', async () => {
    const { queue, state } = setup([seg(1), seg(2)], (batch) => ({
        status: 200,
        segments: batch.segments.map((segment) => (name(seg(1)) === name(segment) ? OUT_OF_TIME : UNANSWERED)),
    }));
    await queue.kick();

    assert.deepEqual(state.asked, [[name(seg(1)), name(seg(2))], [name(seg(2))], [name(seg(2))]]);
    assert.deepEqual(state.waits, [1500, 4000]);
    assert.equal(queue.status().phase, PHASE_FAILED);
    assert.equal(queue.status().none, 0);
    assert.deepEqual([...queue.status().states.values()], [SEGMENT_FAILED, SEGMENT_FAILED]);
});

test('running out of time does not use up the retries of a later network error', async () => {
    const { queue, state } = setup([seg(1)], (batch, call) => (1 === call ? firstOutOfTime(batch) : { status: 0 }));
    await queue.kick();
    assert.equal(queue.degraded, false);

    state.open.push(seg(6));
    await queue.kick();

    assert.deepEqual(state.asked, [[name(seg(1))], [name(seg(6))], [name(seg(6))], [name(seg(6))]]);
    assert.deepEqual(state.waits, [1500, 4000]);
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('once the parked segment is gone nothing is left to report', async () => {
    const { queue, state } = setup([seg(1)], firstOutOfTime);
    await queue.kick();

    state.open.length = 0;
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.deepEqual(routingNotice(queue.status()), { busy: false, text: '', action: null });
});

test('the requester tells a running-time limit apart from an outage', async () => {
    const request = segmentRequester({
        fetch: async () => ({
            status: 200,
            redirected: false,
            headers: { get: () => null },
            json: async () => ({ segments: [{ failed: true, timeout: true }, { failed: true }, { timeout: true }, null] }),
        }),
        url: '/abschnitt',
        csrf: 'token',
        decode: () => [],
    });

    const answer = await request({ profile: 'trekking', preference: 'balanced', segments: [] });

    assert.deepEqual(answer.segments, [OUT_OF_TIME, UNANSWERED, null, null]);
});
