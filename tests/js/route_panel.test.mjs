// Wann der Routeneditor neu einpasst, weil das Bedienfeld gewachsen ist (route_panel.js).
import { test } from 'node:test';
import assert from 'node:assert/strict';

import { coveredByPanel, inside } from '../../assets/lib/route_panel.js';

// Schmaler Schirm, 536 x 579: Das Feld liegt ueber der ganzen Breite, frei ist, was darunter bleibt.
const free = (top) => ({ left: 30, top, right: 476, bottom: 539 });

test('a route inside the free part is inside, with two pixels of slack', () => {
    assert.equal(inside({ left: 40, top: 260, right: 400, bottom: 500 }, free(250)), true);
    assert.equal(inside({ left: 28, top: 248, right: 478, bottom: 541 }, free(250)), true);
    assert.equal(inside({ left: 40, top: 240, right: 400, bottom: 500 }, free(250)), false);
    assert.equal(inside({ left: 40, top: 260, right: 400, bottom: 560 }, free(250)), false);
});

test('a fitted route that the grown panel covers is fitted again', () => {
    const box = { left: 40, top: 255, right: 400, bottom: 520 };

    // Meldungszeile (+37) und Hoehenprofil (+97).
    assert.equal(coveredByPanel(box, free(250), free(287)), true);
    assert.equal(coveredByPanel(box, free(250), free(384)), true);
});

test('a route that still fits, or a panel that shrinks, changes nothing', () => {
    assert.equal(coveredByPanel({ left: 40, top: 300, right: 400, bottom: 520 }, free(250), free(287)), false);
    assert.equal(coveredByPanel({ left: 40, top: 300, right: 400, bottom: 520 }, free(287), free(250)), false);
});

test('whoever zoomed in keeps the view', () => {
    // Die Route ragte schon vorher ueber den freien Teil hinaus.
    assert.equal(coveredByPanel({ left: -200, top: 100, right: 900, bottom: 800 }, free(250), free(384)), false);
});
