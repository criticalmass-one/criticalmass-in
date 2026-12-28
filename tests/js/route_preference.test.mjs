import test from 'node:test';
import assert from 'node:assert/strict';

const ROOT = new URL('../../assets/lib/', import.meta.url).href;
const { RouteModel, DEFAULT_PREFERENCE, PREFERENCE_SHORTEST, PREFERENCE_HILLY, MODE_ROUTED, MODE_STRAIGHT } = await import(ROOT + 'route_model.js');
const { SegmentQueue } = await import(ROOT + 'route_segment_queue.js');

const A = [53.55, 9.99];
const B = [53.56, 10.0];
const C = [53.57, 10.01];
const D = [53.58, 10.02];
const course = (from, to) => [[from[0], from[1], 10], [(from[0] + to[0]) / 2, (from[1] + to[1]) / 2 + 0.001, 12], [to[0], to[1], 14]];

function routedModel() {
    const model = new RouteModel();
    model.append(A, MODE_ROUTED);
    model.append(B, MODE_ROUTED);
    model.append(C, MODE_STRAIGHT);
    model.append(D, MODE_ROUTED);
    model.resolve(model.segments[0].id, course(A, B));
    model.resolve(model.segments[2].id, course(C, D));

    return model;
}

test('constants match the server enum', () => {
    assert.equal(DEFAULT_PREFERENCE, 'balanced');
    assert.equal(PREFERENCE_SHORTEST, 'shortest');
    assert.equal(PREFERENCE_HILLY, 'hilly');
    assert.equal(new RouteModel().preference, 'balanced');
});

test('setPreference: one undo step, routed segments pending with new ids and old course', () => {
    const model = routedModel();
    const before = model.segments;
    const steps = model.undoStack.length;

    assert.equal(model.pending().length, 0);
    assert.equal(model.setPreference('flat'), true);
    assert.equal(model.preference, 'flat');
    assert.equal(model.undoStack.length, steps + 1);

    assert.equal(model.segments[0].pending, true);
    assert.notEqual(model.segments[0].id, before[0].id);
    assert.equal(model.segments[0].points, before[0].points);
    assert.equal(model.segments[1], before[1], 'straight segment untouched');
    assert.equal(model.segments[2].pending, true);
    assert.equal(model.pending().length, 2);

    // An answer for the old id is void.
    assert.equal(model.resolve(before[0].id, course(A, B)), false);

    assert.equal(model.undo(), true);
    assert.equal(model.preference, 'balanced');
    assert.equal(model.segments, before);
    assert.equal(model.pending().length, 0);

    assert.equal(model.redo(), true);
    assert.equal(model.preference, 'flat');
    assert.equal(model.pending().length, 2);
});

test('setPreference: same, empty or non-string value changes nothing', () => {
    const model = routedModel();
    const steps = model.undoStack.length;

    for (const value of ['balanced', '', null, undefined, 5]) {
        assert.equal(model.setPreference(value), false);
    }

    assert.equal(model.undoStack.length, steps);
    assert.equal(model.preference, 'balanced');
});

test('setPreference and setProfile are separate steps; resolve keeps the preference in snapshots', () => {
    const model = routedModel();
    model.setPreference('hilly');
    model.setProfile('gravel');
    const id = model.segments[0].id;
    assert.equal(model.resolve(id, course(A, B)), true);
    assert.equal(model.preference, 'hilly');
    assert.equal(model.profile, 'gravel');
    model.undo();
    assert.equal(model.preference, 'hilly');
    assert.equal(model.profile, 'trekking');
    model.undo();
    assert.equal(model.preference, 'balanced');
    model.redo();
    model.redo();
    assert.equal(model.preference, 'hilly');
    assert.equal(model.profile, 'gravel');
    assert.equal(model.segments[0].pending, false);
});

test('toSaved / fromSaved carry the preference, pending marks survive', () => {
    const model = routedModel();
    model.setPreference('comfortable');
    const saved = model.toSaved();

    assert.equal(saved.preference, 'comfortable');
    assert.equal(saved.waypoints[1].pending, true);

    const again = RouteModel.fromSaved(JSON.parse(JSON.stringify(saved)));
    assert.equal(again.preference, 'comfortable');
    assert.equal(again.pending().length, 2);
    assert.deepEqual(again.toSaved(), saved);
});

test('an old draft without the field is balanced', () => {
    const saved = routedModel().toSaved();
    delete saved.preference;

    assert.equal(RouteModel.fromSaved(saved).preference, 'balanced');
    assert.equal(RouteModel.fromSaved({ ...saved, preference: '' }).preference, 'balanced');
    assert.equal(RouteModel.fromSaved({ ...saved, preference: 7 }).preference, 'balanced');
    assert.equal(RouteModel.fromSaved().preference, 'balanced');
    assert.equal(RouteModel.fromSaved({ preference: 'flat' }).preference, 'flat', 'also on an empty route');
});

test('adopt takes the preference of the other model, undo returns to the old one', () => {
    const model = routedModel();
    const other = RouteModel.fromSaved({ ...routedModel().toSaved(), preference: 'shortest' });
    model.adopt(other);
    assert.equal(model.preference, 'shortest');
    model.undo();
    assert.equal(model.preference, 'balanced');
});

// ---------- Queue ----------

function queueFor(segments, options = {}) {
    const calls = [];
    const state = { open: segments.slice(), resolved: [] };
    const queue = new SegmentQueue({
        pending: () => state.open,
        resolve: (id, points) => {
            const k = state.open.findIndex((segment) => segment.id === id);
            if (-1 === k) {
                return false;
            }
            state.open.splice(k, 1);
            state.resolved.push({ id, points });

            return true;
        },
        request: async (batch) => {
            calls.push(JSON.parse(JSON.stringify(batch)));

            return options.answer ? options.answer(batch, calls.length) : { status: 200, segments: batch.segments.map(({ from, to }) => course(from, to)) };
        },
        wait: async () => {},
        ...options.queue,
    });

    return { queue, calls, state };
}

const five = () => [1, 2, 3, 4, 5].map((id) => ({ id, from: [53.5 + id / 100, 10], to: [53.5 + id / 100, 10.01] }));

test('queue: body is {profile, preference, segments}; default preference is balanced, batch 8', async () => {
    const { queue, calls } = queueFor(five());
    await queue.kick();

    assert.equal(calls.length, 1);
    assert.deepEqual(Object.keys(calls[0]), ['profile', 'preference', 'segments']);
    assert.equal(calls[0].profile, 'trekking');
    assert.equal(calls[0].preference, 'balanced');
    assert.equal(calls[0].segments.length, 5);
});

test('queue: batch size 1 for hilly, read per run', async () => {
    let preference = 'hilly';
    const seen = [];
    const { queue, calls, state } = queueFor(five(), {
        queue: {
            preference: () => preference,
            batchSize: (p) => {
                seen.push(p);

                return PREFERENCE_HILLY === p ? 1 : 8;
            },
        },
        answer: (batch, n) => {
            // After the second call the user switches to "flat": the rest goes out in one batch.
            if (2 === n) {
                preference = 'flat';
            }

            return { status: 200, segments: batch.segments.map(({ from, to }) => course(from, to)) };
        },
    });
    await queue.kick();

    assert.deepEqual(calls.map((call) => [call.preference, call.segments.length]), [['hilly', 1], ['hilly', 1], ['flat', 3]]);
    assert.equal(state.resolved.length, 5);
    assert.ok(seen.every((p) => 'string' === typeof p));
});

test('queue: nonsense batch sizes never drop below one segment', async () => {
    for (const batchSize of [0, -3, NaN, () => undefined, () => 'x']) {
        const { queue, calls } = queueFor(five().slice(0, 2), { queue: { batchSize } });
        await queue.kick();
        assert.deepEqual(calls.map((call) => call.segments.length), [1, 1]);
    }
});

test('queue: cache key starts with the preference; shortest leaves the profile out', () => {
    const { queue } = queueFor([]);
    const segment = { from: A, to: B };

    assert.equal(queue.key(segment, 'trekking', 'flat'), 'flat|trekking|53.55000|9.99000|53.56000|10.00000');
    assert.equal(queue.key(segment, 'trekking'), 'balanced|trekking|53.55000|9.99000|53.56000|10.00000');
    assert.equal(queue.key(segment, 'gravel', 'shortest'), queue.key(segment, 'mtb', 'shortest'));
    assert.ok(queue.key(segment, 'gravel', 'shortest').startsWith('shortest||'));
    assert.notEqual(queue.key(segment, 'gravel', 'flat'), queue.key(segment, 'mtb', 'flat'));

    const keys = ['balanced', 'shortest', 'comfortable', 'flat', 'hilly'].map((p) => queue.key(segment, 'trekking', p));
    assert.equal(new Set(keys).size, 5);
});

test('queue: an answer is reused only for the same preference', async () => {
    let preference = 'balanced';
    let profile = 'trekking';
    const segment = (id) => ({ id, from: A, to: B });
    const { queue, calls, state } = queueFor([segment(1)], { queue: { preference: () => preference, profile: () => profile } });

    await queue.kick();
    assert.equal(calls.length, 1);

    state.open.push(segment(2));
    await queue.kick();
    assert.equal(calls.length, 1, 'same preference: from the cache');

    preference = 'flat';
    state.open.push(segment(3));
    await queue.kick();
    assert.equal(calls.length, 2, 'other preference: asked again');
    assert.equal(calls[1].preference, 'flat');

    preference = 'shortest';
    state.open.push(segment(4));
    await queue.kick();
    assert.equal(calls.length, 3);

    profile = 'mtb';
    state.open.push(segment(5));
    await queue.kick();
    assert.equal(calls.length, 3, 'shortest: the profile does not matter');

    preference = 'balanced';
    state.open.push(segment(6));
    await queue.kick();
    assert.equal(calls.length, 4, 'balanced with another profile: asked');
    assert.equal(state.resolved.length, 6);
});

test('model + queue: switching preference fetches all routed segments again', async () => {
    const model = routedModel();
    const calls = [];
    const queue = new SegmentQueue({
        pending: () => model.pending(),
        resolve: (id, points) => model.resolve(id, points),
        request: async (batch) => {
            calls.push(batch);

            return { status: 200, segments: batch.segments.map(({ from, to }) => course(from, to)) };
        },
        profile: () => model.profile,
        preference: () => model.preference,
        batchSize: (p) => (PREFERENCE_HILLY === p ? 1 : 8),
    });

    model.setPreference('hilly');
    await queue.kick();
    assert.deepEqual(calls.map((call) => [call.preference, call.segments.length]), [['hilly', 1], ['hilly', 1]]);
    assert.equal(model.pending().length, 0);
    assert.equal(model.segments[1].mode, MODE_STRAIGHT);

    model.undo();
    assert.equal(model.preference, 'balanced');
    assert.equal(model.pending().length, 0, 'undo needs no new request');
});
