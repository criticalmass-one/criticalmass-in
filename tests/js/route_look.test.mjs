// Wie die Abschnitte einer Route auf der Karte aussehen (route_look.js).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { DASH, ROUTE_CASING, ROUTE_COLOR, ROUTE_WARNING, segmentLook } from '../../assets/lib/route_look.js';
import { SEGMENT_FAILED, SEGMENT_NO_ROUTE, SEGMENT_OPEN, SEGMENT_WORKING } from '../../assets/lib/route_segment_queue.js';

// Die Farben der Heatmap unter der Route: RAMP in assets/lib/heat_line_layer.js
// (das Modul importiert Leaflet und laesst sich hier nicht laden).
const HEAT_RAMP = ['#2b59ff', '#a020c8', '#f0283c', '#ff9a00', '#ffe94a'];

const STATES = [null, SEGMENT_WORKING, SEGMENT_OPEN, SEGMENT_FAILED, SEGMENT_NO_ROUTE, '', 'unknown'];
const DASHED = [SEGMENT_WORKING, SEGMENT_OPEN, SEGMENT_FAILED, '', 'unknown'];
const SOLID = [null, SEGMENT_NO_ROUTE];

// Farbton in Grad, 0 bis 360.
function hue(hex) {
    const [red, green, blue] = [1, 3, 5].map((start) => parseInt(hex.slice(start, start + 2), 16) / 255);
    const max = Math.max(red, green, blue);
    const min = Math.min(red, green, blue);

    if (max === min) {
        return 0;
    }

    const span = max - min;
    const sixth = max === red ? ((green - blue) / span) % 6 : (max === green ? (blue - red) / span + 2 : (red - green) / span + 4);

    return (sixth * 60 + 360) % 360;
}

test('the hue helper knows the primary colours', () => {
    assert.equal(hue('#ff0000'), 0);
    assert.equal(hue('#00ff00'), 120);
    assert.equal(hue('#0000ff'), 240);
});

test('every state has the light casing', () => {
    for (const state of STATES) {
        assert.ok(segmentLook(state).casing >= 0.9, String(state));
    }

    assert.equal(ROUTE_CASING, '#ffffff');
});

test('what is not routed is dashed widely, with blunt ends', () => {
    for (const state of DASHED) {
        const look = segmentLook(state);
        const [dash, gap] = look.dashArray.split(' ').map(Number);

        assert.ok(dash >= 6, String(state));
        assert.ok(gap >= 8, String(state));
        assert.equal(look.lineCap, 'butt', String(state));
        assert.equal(look.dashArray, DASH);
    }
});

test('the animation of the stylesheet covers one period of the dashes', () => {
    // _route_editor.scss: stroke-dashoffset: -16
    assert.equal(DASH.split(' ').map(Number).reduce((sum, part) => sum + part, 0), 16);
});

test('routed segments and those without a way are solid', () => {
    for (const state of SOLID) {
        const look = segmentLook(state);

        assert.equal(look.dashArray, null, String(state));
        assert.equal(look.lineCap, 'round', String(state));
    }
});

test('only a segment that is being routed moves', () => {
    for (const state of STATES) {
        assert.equal(segmentLook(state).className, SEGMENT_WORKING === state ? 'route-editor__line--working' : '', String(state));
    }
});

test('an outage and a missing way differ in pattern, and both differ from a routed segment in colour', () => {
    const failed = segmentLook(SEGMENT_FAILED);
    const none = segmentLook(SEGMENT_NO_ROUTE);
    const routed = segmentLook(null);

    assert.notEqual(failed.dashArray, none.dashArray);
    assert.equal(failed.color, ROUTE_WARNING);
    assert.equal(none.color, ROUTE_WARNING);
    assert.equal(routed.color, ROUTE_COLOR);
    assert.notEqual(ROUTE_WARNING, ROUTE_COLOR);
});

test('open and working segments keep the colour of the route', () => {
    for (const state of [SEGMENT_WORKING, SEGMENT_OPEN, '']) {
        assert.equal(segmentLook(state).color, ROUTE_COLOR, String(state));
    }
});

test('the warning colour lies outside the colours of the heatmap', () => {
    assert.ok(!HEAT_RAMP.includes(ROUTE_WARNING));
    assert.notEqual(ROUTE_WARNING, '#dc3545');

    const warning = hue(ROUTE_WARNING);

    // Frei ist der Bogen von Gelb (53°) bis Blau (227°); darin liegt die Warnfarbe mit Abstand.
    assert.ok(warning > 80 && warning < 200, String(warning));

    for (const colour of HEAT_RAMP) {
        const distance = Math.abs(hue(colour) - warning);

        assert.ok(Math.min(distance, 360 - distance) >= 30, colour);
    }
});
