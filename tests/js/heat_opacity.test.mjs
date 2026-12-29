// Die Deckkraft der Heatmap unter einer Route je Zoomstufe.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { HEAT_OPACITY, HEAT_OPACITY_MIN, heatOpacity } from '../../assets/lib/heat_opacity.js';

test('up to zoom 13 the heat map keeps its opacity', () => {
    for (const zoom of [0, 6, 12, 13]) {
        assert.equal(heatOpacity(zoom), 0.55, String(zoom));
    }
});

test('from zoom 14 on it fades by 0.08 per level', () => {
    assert.equal(heatOpacity(14), 0.47);
    assert.equal(heatOpacity(15), 0.39);
    assert.equal(heatOpacity(16), 0.31);
});

test('it never fades below the minimum', () => {
    for (const zoom of [17, 18, 22, 1000, Infinity]) {
        assert.equal(heatOpacity(zoom) >= HEAT_OPACITY_MIN, true, String(zoom));
    }

    assert.equal(heatOpacity(17), 0.25);
    assert.equal(heatOpacity(18), 0.25);
    assert.equal(heatOpacity(22), 0.25);
});

test('levels in between are calculated continuously', () => {
    assert.equal(heatOpacity(13.5), 0.51);
    assert.equal(heatOpacity(14.25), 0.45);
});

test('without a finite number the default applies', () => {
    for (const zoom of [NaN, undefined, null, '15', Infinity, -Infinity, {}]) {
        assert.equal(heatOpacity(zoom), HEAT_OPACITY, String(zoom));
    }
});

test('the opacity stays within its limits and never grows with the zoom', () => {
    let previous = Infinity;

    for (let zoom = 0; zoom <= 24; zoom += 0.25) {
        const opacity = heatOpacity(zoom);

        assert.equal(opacity <= HEAT_OPACITY, true, String(zoom));
        assert.equal(opacity >= HEAT_OPACITY_MIN, true, String(zoom));
        assert.equal(opacity <= previous, true, String(zoom));
        previous = opacity;
    }
});
