// Paket 2: move() und remove() ohne Umschalter. Aufruf:
//   npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';
import polylineEncoded from 'polyline-encoded';

const lib = new URL('../../assets/lib/route_model.js', import.meta.url).href;
const { RouteModel, MODE_ROUTED, MODE_STRAIGHT, MODE_IMPORTED } = await import(lib);

const KINDS = [MODE_ROUTED, MODE_STRAIGHT, MODE_IMPORTED];
const DEFAULTS = [MODE_ROUTED, MODE_STRAIGHT];

// Drei Stuetzpunkte, je Abschnitt ein Zwischenpunkt, damit ein alter Verlauf erkennbar ist.
const POINTS = [[53.25, 10.40], [53.255, 10.401], [53.26, 10.40], [53.265, 10.401], [53.27, 10.40]];

function model(first, second) {
    return RouteModel.fromSaved({
        polyline: polylineEncoded.encode(POINTS),
        elevations: null,
        waypoints: [{ i: 0, mode: first }, { i: 2, mode: first }, { i: 4, mode: second }],
        profile: 'trekking',
    });
}

const expected = (kind, mode) => (MODE_ROUTED === kind ? MODE_ROUTED : mode);

test('fromSaved keeps all three kinds, old straight lines included', () => {
    for (const a of KINDS) {
        for (const b of KINDS) {
            assert.deepEqual(model(a, b).segments.map((s) => s.mode), [a, b]);
        }
    }
});

for (const mode of DEFAULTS) {
    for (const a of KINDS) {
        for (const b of KINDS) {
            test(`move middle: ${a}/${b}, editor mode ${mode}`, () => {
                const m = model(a, b);
                assert.equal(m.move(1, [53.26, 10.41], mode), true);
                assert.deepEqual(m.segments.map((s) => s.mode), [expected(a, mode), expected(b, mode)]);
                for (const s of m.segments) {
                    assert.equal(s.points.length, 2, 'new straight course');
                    assert.equal(s.pending, MODE_ROUTED === s.mode);
                }
                assert.equal(m.canUndo(), true);
                m.undo();
                assert.deepEqual(m.segments.map((s) => s.mode), [a, b]);
                assert.equal(m.segments[0].points.length, 3, 'undo restores the old course');
            });

            test(`move first: ${a}/${b}, editor mode ${mode} leaves the far segment alone`, () => {
                const m = model(a, b);
                const far = m.segments[1];
                assert.equal(m.move(0, [53.25, 10.41], mode), true);
                assert.equal(m.segments[0].mode, expected(a, mode));
                assert.equal(m.segments[1], far);
            });

            test(`remove middle: ${a}/${b}, editor mode ${mode}`, () => {
                const m = model(a, b);
                assert.equal(m.remove(1, mode), true);
                assert.equal(m.waypoints.length, 2);
                assert.equal(m.segments.length, 1);
                const want = a === b && MODE_ROUTED === a ? MODE_ROUTED : mode;
                assert.equal(m.segments[0].mode, want);
                assert.equal(m.segments[0].pending, MODE_ROUTED === want);
                assert.equal(m.segments[0].points.length, 2);
            });

            test(`remove end points: ${a}/${b}, editor mode ${mode} keeps the rest untouched`, () => {
                const first = model(a, b);
                const keptLast = first.segments[1];
                assert.equal(first.remove(0, mode), true);
                assert.deepEqual(first.segments, [keptLast]);

                const last = model(a, b);
                const keptFirst = last.segments[0];
                assert.equal(last.remove(2, mode), true);
                assert.deepEqual(last.segments, [keptFirst]);
            });
        }
    }
}

test('setMode is gone', () => {
    assert.equal(typeof RouteModel.prototype.setMode, 'undefined');
});

test('toSaved still writes straight and imported marks after an untouched load', () => {
    const saved = model(MODE_STRAIGHT, MODE_IMPORTED).toSaved();
    const marks = 'string' === typeof saved.waypoints ? JSON.parse(saved.waypoints) : saved.waypoints;
    assert.deepEqual(marks.map((w) => w.mode), [MODE_STRAIGHT, MODE_STRAIGHT, MODE_IMPORTED]);
});
