// wrapLongitude() und das Verankern eines gerechneten Verlaufs an den Stuetzpunkten.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { RouteModel, MODE_ROUTED, wrapLongitude } from '../../assets/lib/route_model.js';

const A = [53.25, 10.40];
const B = [53.27, 10.40];
const C = [53.29, 10.40];

function open(...places) {
    const model = new RouteModel();

    for (const place of places) {
        model.append(place, MODE_ROUTED);
    }

    return model;
}

test('wrapLongitude leaves -180 to 180 alone', () => {
    for (const longitude of [-180, -179.999, -10.5, 0, 10.5, 179.999, 180]) {
        assert.equal(wrapLongitude(longitude), longitude);
    }
});

test('wrapLongitude folds copies of the world back', () => {
    assert.equal(wrapLongitude(190), -170);
    assert.equal(wrapLongitude(-190), 170);
    assert.equal(wrapLongitude(360), 0);
    assert.equal(wrapLongitude(725), 5);
    assert.equal(wrapLongitude(540), -180);
});

test('append stores a waypoint from a copy of the world at its real longitude', () => {
    const model = new RouteModel();
    model.append([53, 370], MODE_ROUTED);

    assert.deepEqual(model.waypoints, [[53, 10]]);
});

test('a course that starts and ends off the waypoints is led there, without heights', () => {
    const model = open(A, B);
    const course = [[53.2501, 10.4002, 12], [53.26, 10.401, 15], [53.2699, 10.4002, 20]];

    assert.equal(model.resolve(model.pending()[0].id, course), true);

    const points = model.segments[0].points;
    assert.equal(points.length, 5);
    assert.deepEqual(points[0], [A[0], A[1], null]);
    assert.deepEqual(points[1], course[0]);
    assert.deepEqual(points[3], course[2]);
    assert.deepEqual(points[4], [B[0], B[1], null]);
});

test('a course that starts and ends on the waypoints gains no point and keeps its heights', () => {
    const model = open(A, B);
    const course = [[A[0] + 5e-7, A[1] - 5e-7, 12], [53.26, 10.401, 15], [B[0] - 5e-7, B[1] + 5e-7, 20]];

    assert.equal(model.resolve(model.pending()[0].id, course), true);

    const points = model.segments[0].points;
    assert.equal(points.length, 3);
    assert.deepEqual(points[0], [A[0], A[1], 12]);
    assert.deepEqual(points[2], [B[0], B[1], 20]);
});

test('heights that are no number become null', () => {
    const model = open(A, B);
    const course = [[A[0], A[1]], [53.26, 10.401, NaN], [53.265, 10.401, '17'], [B[0], B[1], 20]];

    assert.equal(model.resolve(model.pending()[0].id, course), true);

    assert.deepEqual(model.segments[0].points.map((point) => point[2]), [null, null, null, 20]);
});

// Der Ist-Zustand: Der Dienst beginnt auf dem naechsten Weg, der Stuetzpunkt davor hat keine Hoehe.
test('toSaved has no height at a waypoint between two anchored segments', () => {
    const model = open(A, B, C);
    const [first, second] = model.pending();

    model.resolve(first.id, [[53.2501, 10.4002, 12], [53.26, 10.401, 15], [53.2699, 10.4002, 20]]);
    model.resolve(second.id, [[53.2701, 10.4002, 21], [53.28, 10.401, 25], [53.2899, 10.4002, 30]]);

    const saved = model.toSaved();

    assert.deepEqual(saved.waypoints.map((mark) => mark.i), [0, 4, 8]);
    assert.deepEqual(saved.elevations, [null, 12, 15, 20, null, 21, 25, 30, null]);
});
