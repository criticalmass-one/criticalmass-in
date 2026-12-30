import test from 'node:test';
import assert from 'node:assert/strict';
import { ascent, descent, climb, routeProfile } from '../../assets/lib/route_profile.js';

test('ascent unchanged', () => {
    assert.equal(ascent([100, 102, 104, 101, 110]), 13);
    assert.equal(ascent([]), null);
    assert.equal(ascent([null, 5]), 0);
});
test('descent mirrors ascent', () => {
    const h = [100, 102, 104, 101, 110, 108, 90, 91, 92, 80, null, 85];
    assert.equal(descent(h), ascent(h.map((v) => (null === v ? null : -v))));
    assert.equal(ascent(h), descent(h.map((v) => (null === v ? null : -v))));
    assert.equal(descent([100, 98, 96, 99, 90]), 13);
    assert.equal(descent([100, 98.5, 101]), 0);
    assert.equal(descent([]), null);
    assert.deepEqual(climb([null]), { ascent: null, descent: null });
});
test('net height equals ascent - descent up to threshold', () => {
    const h = [10, 50, 20, 70, 0];
    const c = climb(h);
    assert.equal(c.ascent, 90);
    assert.equal(c.descent, 100);
});
test('routeProfile carries descent', () => {
    const model = { segments: [{ points: [[51, 10, 300], [51.01, 10, 250], [51.02, 10, 280]] }] };
    const p = routeProfile(model);
    assert.equal(p.ascent, 30);
    assert.equal(p.descent, 50);
    assert.ok(p.series);
    const flat = routeProfile({ segments: [{ points: [[51, 10, null], [51.01, 10, null]] }] });
    assert.deepEqual([flat.ascent, flat.descent, flat.series], [null, null, null]);
});
