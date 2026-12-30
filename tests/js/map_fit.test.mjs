import test from 'node:test';
import assert from 'node:assert/strict';

import { fitOptions } from '../../assets/lib/map_fit.js';

test('Oben bleibt Platz fuer die Marker', () => {
    const options = fitOptions({ x: 390, y: 300 });

    assert.deepEqual(options.paddingTopLeft, [20, 44]);
    assert.deepEqual(options.paddingBottomRight, [20, 20]);
});

test('Eine verborgene oder sehr kleine Karte bekommt keinen Rand', () => {
    for (const size of [{ x: 0, y: 0 }, { x: 390, y: 60 }, { x: 60, y: 300 }]) {
        const options = fitOptions(size);

        assert.deepEqual(options.paddingTopLeft, [0, 0]);
        assert.deepEqual(options.paddingBottomRight, [0, 0]);
    }
});

test('Die Zoomstufe bleibt endlich', () => {
    assert.ok(Number.isFinite(fitOptions({ x: 390, y: 300 }).maxZoom));
});
