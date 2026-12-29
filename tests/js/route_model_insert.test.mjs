// RouteModel.insert(): ein Stuetzpunkt auf einem bestehenden Abschnitt.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { RouteModel, MODE_ROUTED, MODE_STRAIGHT, MAX_WAYPOINTS, meters } from '../../assets/lib/route_model.js';

const A = [53.25, 10.40];
const B = [53.27, 10.40];

// Ein gerechneter Abschnitt von A nach B mit zwei Zwischenpunkten und Hoehen.
const COURSE = [[53.25, 10.40, 10], [53.256, 10.401, 20], [53.264, 10.401, 40], [53.27, 10.40, 50]];

function routed() {
    const model = new RouteModel();
    model.append(A, MODE_ROUTED);
    model.append(B, MODE_ROUTED);
    assert.equal(model.resolve(model.pending()[0].id, COURSE), true);

    return model;
}

test('insert splits a straight segment at the place on the line, not at the click', () => {
    const model = new RouteModel();
    model.append(A, MODE_STRAIGHT);
    model.append(B, MODE_STRAIGHT);
    const before = model.distance();

    assert.equal(model.insert(0, [53.26, 10.41]), true);

    assert.equal(model.waypoints.length, 3);
    assert.equal(model.segments.length, 2);
    assert.ok(Math.abs(model.waypoints[1][0] - 53.26) < 1e-9);
    assert.ok(Math.abs(model.waypoints[1][1] - 10.40) < 1e-9, 'on the line');
    assert.ok(Math.abs(model.distance() - before) < 1, 'length stays');
    assert.deepEqual(model.segments.map((segment) => segment.mode), [MODE_STRAIGHT, MODE_STRAIGHT]);

    assert.equal(model.undo(), true);
    assert.deepEqual(model.waypoints, [A, B]);
    assert.equal(model.segments.length, 1);
});

test('insert on an existing point of a routed course costs no point', () => {
    const model = routed();
    const count = model.pointCount();

    assert.equal(model.insert(0, [COURSE[1][0], COURSE[1][1]]), true);

    assert.equal(model.pointCount(), count);
    assert.deepEqual(model.waypoints[1], [COURSE[1][0], COURSE[1][1]]);
    assert.deepEqual(model.segments.map((segment) => segment.points.length), [2, 3]);
    assert.equal(model.segments[0].points[1][2], 20);
    assert.equal(model.segments[1].points[0][2], 20);
});

test('insert between two points of a routed course costs exactly one point', () => {
    const model = routed();
    const count = model.pointCount();
    const length = model.distance();

    assert.equal(model.insert(0, [53.26, 10.401]), true);

    assert.equal(model.pointCount(), count + 1);
    assert.deepEqual(model.segments.map((segment) => segment.points.length), [3, 3]);
    assert.ok(Math.abs(model.distance() - length) < 1);

    for (const segment of model.segments) {
        assert.equal(segment.mode, MODE_ROUTED);
        assert.equal(segment.pending, false);
    }

    assert.equal(model.pending().length, 0);

    // Die Hoehen bleiben, am Schnitt liegt der Wert zwischen den Nachbarn.
    assert.deepEqual(model.segments[0].points.slice(0, 2).map((point) => point[2]), [10, 20]);
    assert.deepEqual(model.segments[1].points.slice(1).map((point) => point[2]), [40, 50]);
    const cut = model.segments[0].points[2];
    assert.ok(cut[2] > 20 && cut[2] < 40);
    assert.deepEqual(model.segments[1].points[0], cut);
});

test('insert keeps an open segment open in both halves', () => {
    const model = new RouteModel();
    model.append(A, MODE_ROUTED);
    model.append(B, MODE_ROUTED);
    assert.equal(model.pending().length, 1);

    assert.equal(model.insert(0, [53.26, 10.40]), true);

    assert.equal(model.pending().length, 2);
    assert.deepEqual(model.pending().map((open) => [open.from, open.to]), [[A, model.waypoints[1]], [model.waypoints[1], B]]);
});

test('toSaved numbers the waypoints after an insert: ascending, first 0, last the last point', () => {
    const model = routed();
    model.insert(0, [53.26, 10.401]);

    const saved = model.toSaved();
    const indexes = saved.waypoints.map((mark) => mark.i);

    assert.deepEqual(indexes, [0, 2, 4]);
    assert.equal(saved.elevations.length, 5);
    assert.equal(indexes[indexes.length - 1], model.pointCount() - 1);
});

test('insert returns false and changes nothing', () => {
    const model = routed();
    const [waypoints, segments] = [model.waypoints, model.segments];
    const steps = model.undoStack.length;

    assert.equal(model.insert(1, [53.26, 10.40]), false, 'unknown segment');
    assert.equal(model.insert(-1, [53.26, 10.40]), false, 'unknown segment');
    assert.equal(model.insert(0, [53.24, 10.40]), false, 'at the start');
    assert.equal(model.insert(0, [53.28, 10.40]), false, 'at the end');
    assert.equal(model.insert(0, A), false, 'on the first waypoint');

    assert.equal(model.waypoints, waypoints);
    assert.equal(model.segments, segments);
    assert.equal(model.undoStack.length, steps);
});

test('insert refuses once the route has the most waypoints it may have', () => {
    const model = new RouteModel();

    for (let k = 0; k < MAX_WAYPOINTS; k++) {
        assert.equal(model.append([53 + k * 0.001, 10], MODE_STRAIGHT), true);
    }

    assert.equal(model.waypoints.length, MAX_WAYPOINTS);
    assert.equal(model.insert(0, [53.0005, 10]), false);
    assert.equal(model.waypoints.length, MAX_WAYPOINTS);
    assert.ok(meters(model.waypoints[0], model.waypoints[1]) > 100);
});
