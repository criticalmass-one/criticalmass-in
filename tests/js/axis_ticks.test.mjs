// Die Beschriftung der Laengsachse einer Kurve.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { tickDecimals, tickLabel } from '../../assets/lib/axis_ticks.js';

test('whole steps need no decimals', () => {
    for (const step of [1, 2, 5, 20, 250]) {
        assert.equal(tickDecimals(step), 0, String(step));
    }
});

test('the decimals follow the step', () => {
    assert.equal(tickDecimals(0.5), 1);
    assert.equal(tickDecimals(0.2), 1);
    assert.equal(tickDecimals(2.5), 1);
    assert.equal(tickDecimals(0.25), 2);
    assert.equal(tickDecimals(0.05), 2);
    assert.equal(tickDecimals(0.125), 3);
});

test('rounding noise of the chart library does not add decimals', () => {
    assert.equal(tickDecimals(0.1 + 0.2 - 0.1), 1);
    assert.equal(tickDecimals(0.6000000000000001 - 0.4), 1);
    assert.equal(tickDecimals(1.0000000001), 0);
});

test('there are never more than three decimals', () => {
    assert.equal(tickDecimals(0.0125), 3);
    assert.equal(tickDecimals(0.00001), 3);
});

test('no step, no decimals', () => {
    for (const step of [0, -1, NaN, Infinity, undefined, null]) {
        assert.equal(tickDecimals(step), 0, String(step));
    }
});

test('labels with whole steps read as before', () => {
    assert.equal(tickLabel(5, 5, 'km'), '5 km');
    assert.equal(tickLabel(0, 1, 'km'), '0 km');
    assert.equal(tickLabel(40, 20, 'km'), '40 km');
    // Ohne Tausenderpunkt, wie bisher.
    assert.equal(tickLabel(1000, 100, 'min'), '1000 min');
    // Eine einzige Marke: Schritt 0.
    assert.equal(tickLabel(3.4, 0, 'km'), '3 km');
});

test('labels of a short route carry decimals with a comma, the same number on the whole axis', () => {
    assert.equal(tickLabel(0.2, 0.2, 'km'), '0,2 km');
    assert.equal(tickLabel(1, 0.2, 'km'), '1,0 km');
    assert.equal(tickLabel(0, 2.5, 'km'), '0,0 km');
    assert.equal(tickLabel(2.5, 2.5, 'km'), '2,5 km');
    assert.equal(tickLabel(5, 2.5, 'km'), '5,0 km');
    assert.equal(tickLabel(0.75, 0.25, 'km'), '0,75 km');
    assert.equal(tickLabel(1.5, 0.5, 'min'), '1,5 min');
    // Was Chart.js aus Summen bildet, ist selten glatt.
    assert.equal(tickLabel(0.6000000000000001, 0.2, 'km'), '0,6 km');
});
