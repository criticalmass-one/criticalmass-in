// Der Treffer der Ortssuche, wie der Routeneditor ihn liest (assets/lib/route_search_hit.js).
//
// Aufruf: npm test

import test from 'node:test';
import assert from 'node:assert/strict';

import { hitFrame, searchHit } from '../../assets/lib/route_search_hit.js';

test('Breite und Laenge kommen als Text oder als Zahl', () => {
    assert.deepEqual(searchHit({ lat: '53.2482', lon: '10.4201' }), { place: [53.2482, 10.4201], box: null });
    assert.deepEqual(searchHit({ lat: 53.2482, lon: 10.4201 }), { place: [53.2482, 10.4201], box: null });
    assert.deepEqual(searchHit({ lat: ' -33.45 ', lon: '-70.66' }), { place: [-33.45, -70.66], box: null });
});

test('ohne brauchbaren Ort gibt es keinen Treffer', () => {
    assert.equal(searchHit(null), null);
    assert.equal(searchHit(undefined), null);
    assert.equal(searchHit({}), null);
    assert.equal(searchHit({ lat: '53.2' }), null);
    assert.equal(searchHit({ lat: 'Norden', lon: '10.4' }), null);
    assert.equal(searchHit({ lat: '', lon: '10.4' }), null);
    assert.equal(searchHit({ lat: NaN, lon: 10.4 }), null);
    assert.equal(searchHit({ lat: Infinity, lon: 10.4 }), null);
    assert.equal(searchHit({ lat: null, lon: 10.4 }), null);
    assert.equal(searchHit({ lat: [53.2], lon: 10.4 }), null);
});

test('0/0 ist kein Ort', () => {
    assert.equal(searchHit({ lat: '0', lon: '0' }), null);
    assert.equal(searchHit({ lat: 0, lon: -0 }), null);
    // Auf dem Aequator oder auf dem Nullmeridian liegt dagegen einiges.
    assert.deepEqual(searchHit({ lat: 0, lon: 9.45 })?.place, [0, 9.45]);
    assert.deepEqual(searchHit({ lat: 51.48, lon: 0 })?.place, [51.48, 0]);
});

test('ausserhalb der Erde gibt es keinen Treffer', () => {
    assert.equal(searchHit({ lat: 90.01, lon: 10 }), null);
    assert.equal(searchHit({ lat: -91, lon: 10 }), null);
    assert.equal(searchHit({ lat: 53, lon: 180.5 }), null);
    assert.equal(searchHit({ lat: 53, lon: -181 }), null);
    assert.deepEqual(searchHit({ lat: 90, lon: -180 })?.place, [90, -180]);
});

test('die Grenzen kommen als Sued, Nord, West, Ost und gehen als zwei Ecken hinaus', () => {
    const hit = searchHit({ lat: '53.25', lon: '10.41', boundingbox: ['53.20', '53.30', '10.35', '10.50'] });

    assert.deepEqual(hit, { place: [53.25, 10.41], box: [[53.2, 10.35], [53.3, 10.5]] });
    assert.deepEqual(searchHit({ lat: 53.25, lon: 10.41, boundingbox: [53.2, 53.3, 10.35, 10.5] })?.box, [[53.2, 10.35], [53.3, 10.5]]);
});

test('unvollstaendige Grenzen fallen weg, der Ort bleibt', () => {
    for (const boundingbox of [undefined, null, [], ['53.2', '53.3', '10.35'], ['53.2', '53.3', '10.35', 'Osten'], ['53.2', '53.3', '10.35', ''], [53.2, 53.3, 10.35, NaN], '53.2,53.3,10.35,10.5', [53.2, 53.3, 10.35, 10.5, 1]]) {
        assert.deepEqual(searchHit({ lat: '53.25', lon: '10.41', boundingbox }), { place: [53.25, 10.41], box: null });
    }
});

test('ein Treffer mit Grenzen zeigt die Grenzen, hoechstens Zoom 16', () => {
    const hit = searchHit({ lat: '53.25', lon: '10.41', boundingbox: ['53.20', '53.30', '10.35', '10.50'] });

    assert.deepEqual(hitFrame(hit, 6), { bounds: [[53.2, 10.35], [53.3, 10.5]], maxZoom: 16 });
    assert.deepEqual(hitFrame(hit, 18), { bounds: [[53.2, 10.35], [53.3, 10.5]], maxZoom: 16 });
});

test('ein Treffer ohne Grenzen wird als Ort eingepasst, nicht zentriert', () => {
    const hit = searchHit({ lat: '53.2482', lon: '10.4201' });

    // Mindestens Zoom 15; wer naeher dran ist, bleibt dort.
    assert.deepEqual(hitFrame(hit, 6), { bounds: [[53.2482, 10.4201], [53.2482, 10.4201]], maxZoom: 15 });
    assert.deepEqual(hitFrame(hit, 15), { bounds: [[53.2482, 10.4201], [53.2482, 10.4201]], maxZoom: 15 });
    assert.deepEqual(hitFrame(hit, 17.5), { bounds: [[53.2482, 10.4201], [53.2482, 10.4201]], maxZoom: 17.5 });
    assert.equal(hitFrame(hit, undefined).maxZoom, 15);
});
