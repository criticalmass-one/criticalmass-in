// Kurze Luecken in den Hoehen (Stuetzpunkte neben dem gerechneten Verlauf): in der
// Kurve gefuellt, in Anstieg und Abstieg nicht. Aufruf:
//   npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { RouteModel, MODE_ROUTED } from '../../assets/lib/route_model.js';
import { MAX_HEIGHT_GAP_METERS, climb, cumulativeKilometers, fillHeightGaps, routeProfile } from '../../assets/lib/route_profile.js';

// Ein Tausendstel Grad Breite sind rund 111 m.
const north = (...thousandths) => thousandths.map((t) => [53 + t / 1000, 10]);
const fill = (heights, places, limit) => fillHeightGaps(heights, cumulativeKilometers(places), limit);

test('the limit is the one of the server', () => {
    assert.equal(MAX_HEIGHT_GAP_METERS, 500);
});

test('a short gap is filled by distance', () => {
    assert.deepEqual(fill([10, null, 30], north(0, 1, 4)), [10, 15, 30]);
    assert.deepEqual(fill([10, null, null, null, 50], north(0, 1, 2, 3, 4)), [10, 20, 30, 40, 50]);
});

test('gaps at the ends take the nearest height; zero is a height', () => {
    assert.deepEqual(fill([null, 12, 0, null], north(0, 0.5, 10, 10.5)), [12, 12, 0, 0]);
});

test('gaps longer than the limit stay empty, between heights and at the ends', () => {
    assert.deepEqual(fill([10, null, 30, null, 60], north(0, 2, 4, 7, 11)), [10, 20, 30, null, 60]);
    // Die Folge zaehlt als Ganzes.
    assert.deepEqual(fill([10, null, null, 30], north(0, 1, 6, 7)), [10, null, null, 30]);
    assert.deepEqual(fill([null, 30, 40, null], north(0, 4, 5, 12)), [30, 30, 40, null]);
    assert.deepEqual(fill([10, null, 30], north(0, 1, 2), 100), [10, null, 30]);
});

test('without any height nothing is invented, and the input stays as it is', () => {
    const bare = [null, null, null];
    assert.deepEqual(fill(bare, north(0, 1, 2)), [null, null, null]);

    const heights = [10, null, 30];
    const filled = fill(heights, north(0, 1, 2));
    assert.deepEqual(heights, [10, null, 30]);
    assert.notEqual(filled, heights);
    assert.deepEqual(fill([], []), []);
});

test('a point on top of its neighbours takes the height before it', () => {
    assert.deepEqual(fill([10, null, 30], [[53, 10], [53, 10], [53, 10]]), [10, 10, 30]);
});

test('waypoints off the routed course leave no hole in the curve of the editor', () => {
    const model = new RouteModel();
    model.append([53.25, 10.40], MODE_ROUTED);
    model.append([53.27, 10.40], MODE_ROUTED);

    // Der Verlauf beginnt und endet rund 100 m neben den Stuetzpunkten.
    assert.equal(model.resolve(model.pending()[0].id, [[53.2509, 10.4, 12], [53.26, 10.401, 15], [53.2691, 10.4, 20]]), true);
    assert.equal(model.segments[0].points[0][2], null);
    assert.equal(model.segments[0].points.at(-1)[2], null);

    const profile = routeProfile(model);

    assert.deepEqual(profile.series.elevation, [12, 12, 15, 20, 20]);
    assert.deepEqual(profile.series.places[0], [53.25, 10.4]);
    // Gespeichert wird weiter die Luecke.
    assert.deepEqual(model.toSaved().elevations, [null, 12, 15, 20, null]);
});

test('ascent and descent are counted from the raw heights', () => {
    const heights = [100, 102, null, 104];
    const places = north(0, 1, 2, 3);
    const model = { segments: [{ points: places.map((place, i) => [place[0], place[1], heights[i]]) }] };

    const profile = routeProfile(model);

    // Die Kurve zeigt den Zwischenwert …
    assert.deepEqual(profile.series.elevation, [100, 102, 103, 104]);
    // … der Anstieg rechnet ohne ihn: Mit 103 loeste die Schwelle frueher aus, und es blieben 3 m.
    assert.deepEqual({ ascent: profile.ascent, descent: profile.descent }, climb(heights));
    assert.equal(profile.ascent, 4);
    assert.equal(climb([100, 102, 103, 104]).ascent, 3);
});

test('a long straight stretch stays a gap in the curve', () => {
    const places = north(0, 1, 2, 10, 11, 12);
    const heights = [10, 12, null, null, 30, 31];
    const model = { segments: [{ points: places.map((place, i) => [place[0], place[1], heights[i]]) }] };

    assert.deepEqual(routeProfile(model).series.elevation, [10, 12, null, null, 30, 31]);
});
