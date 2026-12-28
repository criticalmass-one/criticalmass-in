// In welche Stuecke die Ansicht den Verlauf einer gespeicherten Route teilt (route_runs.js).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { routeRuns } from '../../assets/lib/route_runs.js';

const mark = (i, mode, pending) => (pending ? { i, mode, pending: true } : { i, mode });

test('without waypoints the course is one computed piece', () => {
    assert.deepEqual(routeRuns(5, null), [{ from: 0, to: 4, open: false }]);
    assert.deepEqual(routeRuns(5, []), [{ from: 0, to: 4, open: false }]);
    assert.deepEqual(routeRuns(1, null), []);
    assert.deepEqual(routeRuns(0, [mark(0, 'routed')]), []);
});

test('a routed section of two points or with the pending mark is open', () => {
    const runs = routeRuns(12, [mark(0, 'routed'), mark(5, 'routed'), mark(6, 'routed'), mark(9, 'routed', true), mark(11, 'routed')]);

    assert.deepEqual(runs, [
        { from: 0, to: 5, open: false },
        { from: 5, to: 9, open: true },
        { from: 9, to: 11, open: false },
    ]);
});

test('straight and imported sections are what they are, even with two points', () => {
    assert.deepEqual(routeRuns(4, [mark(0, 'straight'), mark(1, 'straight'), mark(2, 'imported'), mark(3, 'straight', true)]), [{ from: 0, to: 3, open: false }]);
});

test('the pieces share their end points and cover the whole course', () => {
    const runs = routeRuns(8, [mark(0, 'routed'), mark(1, 'routed'), mark(4, 'routed'), mark(7, 'routed', true)]);

    assert.equal(runs[0].from, 0);
    assert.equal(runs[runs.length - 1].to, 7);

    for (let index = 1; index < runs.length; index++) {
        assert.equal(runs[index].from, runs[index - 1].to);
        assert.notEqual(runs[index].open, runs[index - 1].open);
    }
});

test('waypoints that do not fit the course leave it as one piece', () => {
    const whole = [{ from: 0, to: 5, open: false }];

    assert.deepEqual(routeRuns(6, [mark(0, 'routed'), mark(9, 'routed', true)]), whole);
    assert.deepEqual(routeRuns(6, [mark(1, 'routed'), mark(5, 'routed', true)]), whole);
    assert.deepEqual(routeRuns(6, [mark(0, 'routed'), mark(3, 'routed', true)]), whole);
    assert.deepEqual(routeRuns(6, [mark(0, 'routed'), mark(3, 'routed'), mark(3, 'routed'), mark(5, 'routed')]), whole);
    assert.deepEqual(routeRuns(6, [mark(0, 'routed'), null, mark(5, 'routed')]), whole);
    assert.deepEqual(routeRuns(6, 'unsinn'), whole);
});
