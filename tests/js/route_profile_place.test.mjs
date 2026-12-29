// cumulativeKilometers() und placeAt(): der Ort zu einer Stelle der Kurve.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { cumulativeKilometers, placeAt } from '../../assets/lib/route_profile.js';

const POINTS = [[53.00, 10.00, 5], [53.01, 10.00, 6], [53.03, 10.02, 7]];

test('cumulativeKilometers: nothing, one point, three points', () => {
    assert.deepEqual(cumulativeKilometers([]), []);
    assert.deepEqual(cumulativeKilometers([[53, 10]]), [0]);

    const kilometers = cumulativeKilometers(POINTS);

    assert.equal(kilometers.length, 3);
    assert.equal(kilometers[0], 0);
    assert.ok(Math.abs(kilometers[1] - 1.112) < 0.001);
    assert.ok(kilometers[2] > kilometers[1]);
});

test('placeAt is null without a course and without a number', () => {
    const kilometers = cumulativeKilometers(POINTS);

    assert.equal(placeAt([], [], 1), null);
    assert.equal(placeAt(POINTS, kilometers, NaN), null);
    assert.equal(placeAt(POINTS, kilometers, undefined), null);
});

test('placeAt stops at both ends', () => {
    const kilometers = cumulativeKilometers(POINTS);

    assert.deepEqual(placeAt(POINTS, kilometers, 0), [53.00, 10.00]);
    assert.deepEqual(placeAt(POINTS, kilometers, -3), [53.00, 10.00]);
    assert.deepEqual(placeAt(POINTS, kilometers, kilometers[2]), [53.03, 10.02]);
    assert.deepEqual(placeAt(POINTS, kilometers, 999), [53.03, 10.02]);
});

test('placeAt averages between two points and hits a point exactly', () => {
    const kilometers = cumulativeKilometers(POINTS);

    const half = placeAt(POINTS, kilometers, kilometers[1] / 2);
    assert.ok(Math.abs(half[0] - 53.005) < 1e-9);
    assert.ok(Math.abs(half[1] - 10.00) < 1e-9);

    assert.deepEqual(placeAt(POINTS, kilometers, kilometers[1]), [53.01, 10.00]);

    const later = placeAt(POINTS, kilometers, (kilometers[1] + kilometers[2]) / 2);
    assert.ok(Math.abs(later[0] - 53.02) < 1e-9);
    assert.ok(Math.abs(later[1] - 10.01) < 1e-9);
});

test('placeAt answers for a single point', () => {
    assert.deepEqual(placeAt([[53, 10]], [0], 0.5), [53, 10]);
});
