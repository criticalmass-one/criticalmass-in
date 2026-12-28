// Was nach dem Warten auf offene Abschnitte mit dem Speichern geschieht (route_routing_notice.js).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { SAVE_HOLD, SAVE_SEND, SAVE_STAY, saveOutcome } from '../../assets/lib/route_routing_notice.js';

test('everything computed and untouched: the form goes out', () => {
    assert.equal(saveOutcome({ points: 2, open: 0, changed: false }), SAVE_SEND);
    assert.equal(saveOutcome({ points: 40, open: 0, changed: false }), SAVE_SEND);
});

test('something still open: saving holds', () => {
    assert.equal(saveOutcome({ points: 3, open: 1, changed: false }), SAVE_HOLD);
});

test('a route cleared or cut down to one point while waiting is never sent', () => {
    assert.equal(saveOutcome({ points: 0, open: 0, changed: true }), SAVE_STAY);
    assert.equal(saveOutcome({ points: 1, open: 0, changed: true }), SAVE_STAY);
    // Auch wenn niemand eine Aenderung gemeldet hat: Ohne zwei Punkte gibt es nichts zu speichern.
    assert.equal(saveOutcome({ points: 1, open: 0, changed: false }), SAVE_STAY);
});

test('any change while waiting keeps the form back, whatever is left', () => {
    assert.equal(saveOutcome({ points: 5, open: 0, changed: true }), SAVE_STAY);
    assert.equal(saveOutcome({ points: 5, open: 2, changed: true }), SAVE_STAY);
});
