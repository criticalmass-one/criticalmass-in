// Flaechen zum Unkenntlichmachen: Aufziehen, Verschieben, Groesse aendern und
// die Umrechnung in Bildpunkte, die der Server bekommt.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    MAX_AREAS,
    canAdd,
    clampRect,
    deletePlacement,
    isTap,
    isTooSmall,
    moveRect,
    normalizeRect,
    resizeRect,
    toFraction,
    toImageSpace,
} from '../../assets/lib/censor_areas.js';

const near = (actual, expected, message) => assert.ok(Math.abs(actual - expected) < 1e-9, `${message ?? ''} ${actual} != ${expected}`);

const nearRect = (actual, expected) => {
    for (const key of ['x', 'y', 'width', 'height']) {
        near(actual[key], expected[key], key);
    }
};

test('a point on the screen becomes a fraction of the displayed image', () => {
    assert.deepEqual(toFraction({ x: 200, y: 150 }, { width: 800, height: 600 }), { x: 0.25, y: 0.25 });
});

test('points outside the image are pulled to its edge', () => {
    assert.deepEqual(toFraction({ x: -20, y: 700 }, { width: 800, height: 600 }), { x: 0, y: 1 });
    assert.deepEqual(toFraction({ x: 900, y: -1 }, { width: 800, height: 600 }), { x: 1, y: 0 });
});

test('an image that is not laid out yet yields no position', () => {
    assert.deepEqual(toFraction({ x: 10, y: 10 }, { width: 0, height: 0 }), { x: 0, y: 0 });
    assert.deepEqual(toFraction({ x: NaN, y: undefined }, { width: 800, height: 600 }), { x: 0, y: 0 });
});

test('dragging in any of the four directions gives the same area', () => {
    const expected = { x: 0.2, y: 0.3, width: 0.4, height: 0.2 };
    const corners = [
        [{ x: 0.2, y: 0.3 }, { x: 0.6, y: 0.5 }],
        [{ x: 0.6, y: 0.5 }, { x: 0.2, y: 0.3 }],
        [{ x: 0.6, y: 0.3 }, { x: 0.2, y: 0.5 }],
        [{ x: 0.2, y: 0.5 }, { x: 0.6, y: 0.3 }],
    ];

    for (const [a, b] of corners) {
        nearRect(normalizeRect(a, b), expected);
    }
});

test('an area is clipped to the image', () => {
    nearRect(clampRect({ x: 0.8, y: -0.1, width: 0.5, height: 0.3 }), { x: 0.8, y: 0, width: 0.2, height: 0.2 });
    nearRect(clampRect({ x: 1.2, y: 0.5, width: 0.2, height: 0.2 }), { x: 1, y: 0.5, width: 0, height: 0.2 });
});

test('moving keeps the size and stops at the edges', () => {
    const rect = { x: 0.7, y: 0.1, width: 0.2, height: 0.2 };

    nearRect(moveRect(rect, 0.05, 0.05), { x: 0.75, y: 0.15, width: 0.2, height: 0.2 });
    nearRect(moveRect(rect, 0.5, -0.5), { x: 0.8, y: 0, width: 0.2, height: 0.2 });
    nearRect(moveRect(rect, -2, 2), { x: 0, y: 0.8, width: 0.2, height: 0.2 });
});

test('each corner handle moves its corner and leaves the opposite one alone', () => {
    const rect = { x: 0.2, y: 0.2, width: 0.4, height: 0.4 };

    nearRect(resizeRect(rect, 'se', 0.1, 0.2), { x: 0.2, y: 0.2, width: 0.5, height: 0.6 });
    nearRect(resizeRect(rect, 'nw', 0.1, 0.1), { x: 0.3, y: 0.3, width: 0.3, height: 0.3 });
    nearRect(resizeRect(rect, 'ne', 0.1, -0.1), { x: 0.2, y: 0.1, width: 0.5, height: 0.5 });
    nearRect(resizeRect(rect, 'sw', -0.1, 0.1), { x: 0.1, y: 0.2, width: 0.5, height: 0.5 });
});

test('a handle dragged past the opposite corner flips the area instead of going negative', () => {
    const flipped = resizeRect({ x: 0.2, y: 0.2, width: 0.4, height: 0.4 }, 'se', -0.6, -0.5);

    nearRect(flipped, { x: 0, y: 0.1, width: 0.2, height: 0.1 });
});

test('a handle cannot leave the image', () => {
    nearRect(resizeRect({ x: 0.5, y: 0.5, width: 0.3, height: 0.3 }, 'se', 5, 5), { x: 0.5, y: 0.5, width: 0.5, height: 0.5 });
    nearRect(resizeRect({ x: 0.5, y: 0.5, width: 0.3, height: 0.3 }, 'nw', -5, -5), { x: 0, y: 0, width: 0.8, height: 0.8 });
});

test('a tap without dragging is too small to be an area', () => {
    const displayed = { width: 800, height: 600 };

    assert.equal(isTooSmall({ x: 0.1, y: 0.1, width: 0.005, height: 0.2 }, displayed, 8), true);
    assert.equal(isTooSmall({ x: 0.1, y: 0.1, width: 0.2, height: 0.005 }, displayed, 8), true);
    assert.equal(isTooSmall({ x: 0.1, y: 0.1, width: 0.01, height: 0.02 }, displayed, 8), false);
});

test('the limit of areas matches the server', () => {
    assert.equal(MAX_AREAS, 50);
    assert.equal(canAdd(new Array(49).fill({})), true);
    assert.equal(canAdd(new Array(50).fill({})), false);
});

test('areas are sent in whole pixels of the shown rendition', () => {
    const result = toImageSpace([{ x: 0.25, y: 0.5, width: 0.125, height: 0.25 }], { width: 1600, height: 1067 });

    assert.equal(result.width, 1600);
    assert.deepEqual(result.areas, [{ x: 400, y: 533, width: 200, height: 268 }]);
});

test('the size on the screen does not matter: phone, desktop and a fractional width give the same pixels', () => {
    const natural = { width: 1600, height: 1067 };
    const results = [];

    for (const displayedWidth of [800, 375, 733.5, 1600, 2400]) {
        const displayed = { width: displayedWidth, height: displayedWidth * 1067 / 1600 };
        // Dieselbe Stelle im Bild, auf jedem Bildschirm an anderen Koordinaten.
        const a = toFraction({ x: displayed.width * 0.3, y: displayed.height * 0.2 }, displayed);
        const b = toFraction({ x: displayed.width * 0.55, y: displayed.height * 0.65 }, displayed);

        results.push(toImageSpace([normalizeRect(a, b)], natural));
    }

    for (const result of results) {
        assert.deepEqual(result, results[0]);
    }

    assert.deepEqual(results[0].areas, [{ x: 480, y: 213, width: 400, height: 481 }]);
});

test('portrait images use the height for y', () => {
    const result = toImageSpace([{ x: 0.5, y: 0.5, width: 0.5, height: 0.5 }], { width: 1067, height: 1600 });

    assert.equal(result.width, 1067);
    assert.equal(result.height, 1600);
    assert.deepEqual(result.areas, [{ x: 533, y: 800, width: 534, height: 800 }]);
});

test('a rendition smaller than its display is still measured in its own pixels', () => {
    // 640 x 480 Original, auf 1200 Bildpunkte Breite hochgezogen.
    const displayed = { width: 1200, height: 900 };
    const rect = normalizeRect(toFraction({ x: 300, y: 225 }, displayed), toFraction({ x: 600, y: 450 }, displayed));

    assert.deepEqual(toImageSpace([rect], { width: 640, height: 480 }), {
        width: 640,
        height: 480,
        areas: [{ x: 160, y: 120, width: 160, height: 120 }],
    });
});

test('rounding goes outwards so no partly covered pixel is left out', () => {
    const result = toImageSpace([{ x: 0.1003, y: 0.2003, width: 0.1, height: 0.1 }], { width: 1000, height: 1000 });

    // 100,3 … 200,3 und 200,3 … 300,3
    assert.deepEqual(result.areas, [{ x: 100, y: 200, width: 101, height: 101 }]);
});

test('floating point noise does not cost an extra pixel', () => {
    const result = toImageSpace([{ x: 0.1, y: 0.1, width: 0.2, height: 0.2 }], { width: 1000, height: 1000 });

    // 0.1 + 0.2 ist 0.30000000000000004.
    assert.deepEqual(result.areas, [{ x: 100, y: 100, width: 200, height: 200 }]);
});

test('nothing ever reaches beyond the image', () => {
    const natural = { width: 1600, height: 1067 };
    const result = toImageSpace([
        { x: 0.9, y: 0.9, width: 0.5, height: 0.5 },
        { x: -0.2, y: -0.2, width: 0.3, height: 0.3 },
        { x: 0.999999, y: 0.999999, width: 0.000001, height: 0.000001 },
    ], natural);

    assert.equal(result.areas.length, 3);

    for (const area of result.areas) {
        assert.ok(area.x >= 0 && area.y >= 0);
        assert.ok(area.x < natural.width, 'the server refuses x at or beyond the width');
        assert.ok(area.width >= 1 && area.height >= 1);
        assert.ok(area.x + area.width <= natural.width);
        assert.ok(area.y + area.height <= natural.height);
        assert.ok(Number.isInteger(area.x) && Number.isInteger(area.y) && Number.isInteger(area.width) && Number.isInteger(area.height));
    }

    assert.deepEqual(result.areas[2], { x: 1599, y: 1066, width: 1, height: 1 });
});

test('areas without size are left out', () => {
    const result = toImageSpace([
        { x: 0.5, y: 0.5, width: 0, height: 0.1 },
        { x: 1.5, y: 0.5, width: 0.1, height: 0.1 },
        { x: 0.1, y: 0.1, width: 0.1, height: 0.1 },
    ], { width: 100, height: 100 });

    assert.deepEqual(result.areas, [{ x: 10, y: 10, width: 10, height: 10 }]);
});

test('an image that has not loaded yields nothing to send', () => {
    assert.deepEqual(toImageSpace([{ x: 0.1, y: 0.1, width: 0.1, height: 0.1 }], { width: 0, height: 0 }), { width: 0, height: 0, areas: [] });
    assert.deepEqual(toImageSpace([{ x: 0.1, y: 0.1, width: 0.1, height: 0.1 }], undefined), { width: 0, height: 0, areas: [] });
});

test('a short touch is a tap, a longer movement is a drag', () => {
    assert.equal(isTap({ x: 100, y: 100 }, { x: 100, y: 100 }, 6), true);
    assert.equal(isTap({ x: 100, y: 100 }, { x: 103, y: 96 }, 6), true);
    assert.equal(isTap({ x: 100, y: 100 }, { x: 120, y: 120 }, 6), false);
    assert.equal(isTap({ x: 100, y: 100 }, { x: 100, y: 107 }, 6), false);
});

test('the delete button sits above the area, below it near the top edge, inside only without room', () => {
    assert.equal(deletePlacement({ x: 0.1, y: 0.5, width: 0.1, height: 0.1 }, 400, 36), 'above');
    assert.equal(deletePlacement({ x: 0.1, y: 0.09, width: 0.1, height: 0.1 }, 400, 36), 'above');
    assert.equal(deletePlacement({ x: 0.1, y: 0.05, width: 0.1, height: 0.1 }, 400, 36), 'below');
    assert.equal(deletePlacement({ x: 0.1, y: 0, width: 0.1, height: 1 }, 400, 36), 'inside');
    assert.equal(deletePlacement({ x: 0.1, y: 0.05, width: 0.1, height: 0.9 }, 400, 36), 'inside');
});

test('an image without a height leaves the delete button inside', () => {
    assert.equal(deletePlacement({ x: 0.1, y: 0.5, width: 0.1, height: 0.1 }, 0, 36), 'inside');
    assert.equal(deletePlacement({ x: 0.1, y: 0.5, width: 0.1, height: 0.1 }, NaN, 36), 'inside');
});
