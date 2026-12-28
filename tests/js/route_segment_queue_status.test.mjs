// Rueckmeldung beim Routing: Phasen, Frist, Wiederholungen, „kein Weg“. Aufruf:
//   npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';

const ROOT = new URL('../../assets/lib/', import.meta.url).href;
const Q = await import(ROOT + 'route_segment_queue.js');
const { SegmentQueue, PHASE_IDLE, PHASE_WORKING, PHASE_FAILED, PHASE_EXPIRED, SEGMENT_WORKING, SEGMENT_FAILED, SEGMENT_NO_ROUTE, SEGMENT_OPEN } = Q;
const { RouteModel, MODE_ROUTED } = await import(ROOT + 'route_model.js');

const course = (from, to) => [[from[0], from[1], 10], [(from[0] + to[0]) / 2, (from[1] + to[1]) / 2 + 0.001, 12], [to[0], to[1], 14]];
const seg = (id) => ({ id, from: [53.5 + id / 100, 10], to: [53.5 + id / 100, 10.01] });

function setup(segments, answer, extra = {}) {
    const state = { open: segments.slice(), calls: 0, waits: [], phases: [], profile: 'trekking' };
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
        request: async (batch, signal) => {
            state.calls++;

            return answer(batch, state.calls, signal);
        },
        wait: async (ms) => {
            state.waits.push(ms);
        },
        profile: () => state.profile,
        onChange: () => state.phases.push(queue.status().phase),
        ...extra,
    });

    return { queue, state };
}

const ok = (batch) => ({ status: 200, segments: batch.segments.map(({ from, to }) => course(from, to)) });

test('success: working while asked, idle afterwards', async () => {
    const { queue, state } = setup([seg(1), seg(2)], ok);
    const run = queue.kick();

    assert.equal(queue.status().phase, PHASE_WORKING);
    assert.deepEqual([...queue.status().states.values()], [SEGMENT_WORKING, SEGMENT_WORKING]);
    await run;
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.equal(queue.status().states.size, 0);
    assert.equal(state.phases[0], PHASE_WORKING);
    assert.equal(state.phases.at(-1), PHASE_IDLE);
});

for (const status of [503, 500, 502, 0]) {
    test(`status ${status}: two spaced retries, then failed and silent`, async () => {
        const { queue, state } = setup([seg(1)], () => ({ status }));
        await queue.kick();

        assert.equal(state.calls, 3);
        assert.deepEqual(state.waits, [1500, 4000]);
        assert.equal(queue.status().phase, PHASE_FAILED);
        assert.deepEqual([...queue.status().states.values()], [SEGMENT_FAILED]);
        assert.equal(queue.running, null);
    });
}

test('a thrown request (network) counts like status 0', async () => {
    const { queue, state } = setup([seg(1)], () => {
        throw new Error('offline');
    });
    await queue.kick();
    assert.equal(state.calls, 3);
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('after a failure every kick is exactly one attempt; retry() finishes once the service is back', async () => {
    let up = false;
    const { queue, state } = setup([seg(1), seg(2)], (batch) => (up ? ok(batch) : { status: 503 }));
    await queue.kick();
    assert.equal(state.calls, 3);

    await queue.kick();
    assert.equal(state.calls, 4);
    assert.equal(queue.status().phase, PHASE_FAILED);
    assert.equal(state.waits.length, 2);

    up = true;
    await queue.retry();
    assert.equal(state.calls, 5);
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.equal(state.open.length, 0);

    // Nach einem Erfolg gibt es wieder die automatischen Versuche.
    up = false;
    state.open.push(seg(3));
    await queue.kick();
    assert.equal(state.calls, 8);
});

test('a recovered retry clears the state without a failed phase', async () => {
    const { queue, state } = setup([seg(1)], (batch, n) => (1 === n ? { status: 503 } : ok(batch)));
    await queue.kick();
    assert.equal(state.calls, 2);
    assert.ok(!state.phases.includes(PHASE_FAILED));
    assert.equal(queue.status().phase, PHASE_IDLE);
});

test('deadline: a request that never answers is aborted and fails at once, without retries', async () => {
    let fire = null;
    let cleared = 0;
    let aborted = false;
    const { queue, state } = setup([seg(1)], (batch, n, signal) => new Promise(() => {
        signal.addEventListener('abort', () => {
            aborted = true;
        });
    }), {
        timer: {
            set: (callback, ms) => {
                assert.equal(ms, 15000);
                fire = callback;

                return 7;
            },
            clear: (handle) => {
                assert.equal(handle, 7);
                cleared++;
            },
        },
    });
    const run = queue.kick();
    assert.equal(queue.status().phase, PHASE_WORKING);
    await new Promise((r) => setImmediate(r));
    fire();
    await run;

    assert.ok(aborted);
    assert.equal(cleared, 1);
    assert.equal(state.calls, 1);
    assert.deepEqual(state.waits, []);
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('the default deadline is a little above the 12 s of the server', () => {
    assert.equal(Q.REQUEST_TIMEOUT_MILLISECONDS, 15000);
});

test('429 waits for Retry-After while working and then goes on', async () => {
    let phaseWhileWaiting = null;
    const { queue, state } = setup([seg(1)], (batch, n) => (n < 3 ? { status: 429, retryAfter: 7 } : ok(batch)), {});
    queue.wait = async (ms) => {
        state.waits.push(ms);
        phaseWhileWaiting = queue.status().phase;
    };
    await queue.kick();

    assert.deepEqual(state.waits, [7000, 7000]);
    assert.equal(phaseWhileWaiting, PHASE_WORKING);
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.ok(!state.phases.includes(PHASE_FAILED));
});

test('429 without a usable header waits five seconds, never more than two minutes', async () => {
    const { queue, state } = setup([seg(1)], (batch, n) => (1 === n ? { status: 429, retryAfter: NaN } : (2 === n ? { status: 429, retryAfter: 9999 } : ok(batch))));
    await queue.kick();
    assert.deepEqual(state.waits, [5000, 120000]);
});

for (const status of [403, 401]) {
    test(`${status}: expired, no retry, later kicks and retry() ask nothing`, async () => {
        const { queue, state } = setup([seg(1)], () => ({ status }));
        await queue.kick();
        assert.equal(state.calls, 1);
        assert.equal(queue.status().phase, PHASE_EXPIRED);
        // Offen, nicht ausgefallen: Der Dienst hat nicht versagt, es fragt nur niemand mehr.
        assert.deepEqual([...queue.status().states.values()], [SEGMENT_OPEN]);

        await queue.kick();
        await queue.retry();
        assert.equal(state.calls, 1);
        assert.equal(queue.status().phase, PHASE_EXPIRED);
    });
}

test('400: failed without automatic retries', async () => {
    const { queue, state } = setup([seg(1)], () => ({ status: 400 }));
    await queue.kick();
    assert.equal(state.calls, 1);
    assert.equal(queue.status().phase, PHASE_FAILED);
});

test('200 without a list of segments is a failure, not “no route”', async () => {
    const { queue } = setup([seg(1)], () => ({ status: 200 }));
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);
    assert.equal(queue.status().none, 0);
});

test('no route: own state, phase idle, not asked again until retry()', async () => {
    const { queue, state } = setup([seg(1), seg(2)], (batch) => ({ status: 200, segments: batch.segments.map((s, i) => (0 === i ? null : course(s.from, s.to))) }));
    await queue.kick();

    let status = queue.status();
    assert.equal(status.phase, PHASE_IDLE);
    assert.equal(status.none, 1);
    assert.deepEqual([...status.states.entries()], [[1, SEGMENT_NO_ROUTE]]);
    assert.equal(state.calls, 1);

    await queue.kick();
    await queue.kick();
    assert.equal(state.calls, 1);

    await queue.retry();
    assert.equal(state.calls, 2);
    assert.equal(queue.status().none, 1);
});

test('no route is remembered per profile: a switch asks again, the way back does not', async () => {
    const { queue, state } = setup([seg(1)], (batch) => ('mtb' === batch.profile ? ok(batch) : { status: 200, segments: [null] }));
    await queue.kick();
    assert.equal(queue.status().none, 1);

    // Wie nach setProfile(): neuer Abschnitt, selbe Strecke.
    state.profile = 'gravel';
    state.open = [seg(1)];
    state.open[0].id = 9;
    assert.equal(queue.status().none, 0);
    await queue.kick();
    assert.equal(state.calls, 2);
    assert.equal(queue.status().none, 1);

    state.profile = 'trekking';
    await queue.kick();
    assert.equal(state.calls, 2);
    assert.equal(queue.status().none, 1);

    state.profile = 'mtb';
    await queue.kick();
    assert.equal(queue.status().none, 0);
    assert.equal(state.open.length, 0);
});

test('a segment above 50 km is “no route” without a request', async () => {
    const { queue, state } = setup([{ id: 1, from: [53, 10], to: [54, 10] }], ok);
    await queue.kick();
    assert.equal(state.calls, 0);
    assert.equal(queue.status().none, 1);
    assert.equal(queue.status().phase, PHASE_IDLE);
});

test('an answer the route refuses (point limit) is not asked for again', async () => {
    const open = [seg(1)];
    let calls = 0;
    const queue = new SegmentQueue({
        pending: () => open,
        resolve: () => false,
        request: async (batch) => {
            calls++;

            return ok(batch);
        },
        wait: async () => {},
    });
    await queue.kick();
    await queue.kick();
    assert.equal(calls, 1);
    assert.equal(queue.status().none, 1);
});

test('an answer for a segment that is gone leaves no mark; the same stretch later comes from the cache', async () => {
    let release;
    const { queue, state } = setup([seg(1)], (batch) => new Promise((resolve) => {
        release = () => resolve(ok(batch));
    }));
    const run = queue.kick();
    await new Promise((r) => setImmediate(r));
    // Der Punkt wurde weg- und zurueckgeschoben: neue Nummer, selbe Strecke.
    state.open = [{ ...seg(1), id: 5 }];
    release();
    await run;

    assert.equal(state.calls, 1);
    assert.equal(state.open.length, 0);
    assert.equal(queue.status().none, 0);
});

test('failed state disappears once nothing is open any more (clear, undo)', async () => {
    const { queue, state } = setup([seg(1)], () => ({ status: 503 }));
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);

    state.open = [];
    assert.equal(queue.status().phase, PHASE_IDLE);
    await queue.kick();
    assert.equal(queue.phase, PHASE_IDLE);
    assert.equal(state.calls, 3);
});

test('stop() aborts the running request and reports nothing afterwards', async () => {
    let aborted = false;
    const { queue, state } = setup([seg(1)], (batch, n, signal) => new Promise((resolve) => {
        signal.addEventListener('abort', () => {
            aborted = true;
            resolve({ status: 0 });
        });
    }));
    const run = queue.kick();
    await new Promise((r) => setImmediate(r));
    const before = state.phases.length;
    queue.stop();
    await run;

    assert.ok(aborted);
    assert.equal(state.phases.length, before);
    assert.equal(state.waits.length, 0);
});

test('onChange fires after each batch, so resolved segments get drawn', async () => {
    const segments = Array.from({ length: 10 }, (_, i) => seg(i + 1));
    const { queue, state } = setup(segments, ok);
    await queue.kick();
    // Anfang, nach Stapel 1, nach Stapel 2 (nichts mehr offen), Ende
    assert.deepEqual(state.phases, [PHASE_WORKING, PHASE_WORKING, PHASE_IDLE, PHASE_IDLE]);
});

test('with the real model: outage, then retry; undo, profile switch and clear tidy up', async () => {
    const model = new RouteModel();
    let up = false;
    const queue = new SegmentQueue({
        pending: () => model.pending(),
        resolve: (id, points) => model.resolve(id, points),
        request: async (batch) => (up ? ok(batch) : { status: 503 }),
        wait: async () => {},
        profile: () => model.profile,
        preference: () => model.preference,
    });

    model.append([53.25, 10.4], MODE_ROUTED);
    model.append([53.26, 10.41], MODE_ROUTED);
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);
    assert.equal(model.pending().length, 1);

    // Rueckgaengig: kein offener Abschnitt mehr, kein Fehler mehr.
    model.undo();
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_IDLE);

    model.redo();
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);

    model.setProfile('gravel');
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);

    up = true;
    await queue.retry();
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.equal(model.pending().length, 0);
    assert.equal(model.segments[0].points.length, 3);

    up = false;
    model.append([53.27, 10.42], MODE_ROUTED);
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_FAILED);
    model.clear();
    await queue.kick();
    assert.equal(queue.status().phase, PHASE_IDLE);
    assert.equal(queue.status().states.size, 0);
});

// ---------- Meldung im Bedienfeld ----------

const { routingNotice, BUSY_TEXT } = await import(ROOT + 'route_routing_notice.js');

test('notice: spinner only while working; one short message per state', () => {
    assert.equal(BUSY_TEXT, 'Route wird berechnet');
    assert.deepEqual(routingNotice({ phase: PHASE_IDLE, none: 0 }), { busy: false, text: '', action: null });
    assert.deepEqual(routingNotice({ phase: PHASE_WORKING, none: 0 }), { busy: true, text: '', action: null });
    assert.deepEqual(routingNotice({ phase: PHASE_FAILED, none: 0 }), { busy: false, text: 'Routing antwortet nicht', action: 'retry' });
    assert.deepEqual(routingNotice({ phase: PHASE_EXPIRED, none: 0 }), { busy: false, text: 'Sitzung abgelaufen', action: 'reload' });
    assert.deepEqual(routingNotice({ phase: PHASE_IDLE, none: 2 }), { busy: false, text: 'Kein Weg gefunden', action: null });
    // Ein Ausfall geht vor; „kein Weg“ bietet kein Wiederholen an.
    assert.deepEqual(routingNotice({ phase: PHASE_FAILED, none: 1 }), { busy: false, text: 'Routing antwortet nicht', action: 'retry' });
    assert.deepEqual(routingNotice({ phase: PHASE_WORKING, none: 1 }), { busy: true, text: 'Kein Weg gefunden', action: null });
});
