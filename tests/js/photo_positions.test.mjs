// Positionen von Fotos: was als Position gilt, wie eine Stelle auf der Karte
// gerundet wird und was in den Formularfeldern steht.
import { test } from 'node:test';
import assert from 'node:assert/strict';

import {
    changedPositions,
    formatCoord,
    fromFields,
    hasPosition,
    insertIndex,
    isValidPosition,
    nudge,
    positionAt,
    samePosition,
    toFields,
    wrapLongitude,
} from '../../assets/lib/photo_positions.js';

test('a position needs two finite numbers inside the globe', () => {
    assert.equal(isValidPosition(53.5611, 9.9895), true);
    assert.equal(isValidPosition(-90, 180), true);
    assert.equal(isValidPosition(90.000001, 10), false);
    assert.equal(isValidPosition(10, -180.000001), false);
    assert.equal(isValidPosition(NaN, 10), false);
    assert.equal(isValidPosition(10, Infinity), false);
    assert.equal(isValidPosition('53.5', 9.9), false);
    assert.equal(isValidPosition(null, 9.9), false);
});

test('zero counts as no position, like on the server', () => {
    assert.equal(isValidPosition(0, 0), false);
    assert.equal(isValidPosition(0, 9.9), false);
    assert.equal(isValidPosition(53.5, 0), false);
    assert.equal(isValidPosition(-0, 9.9), false);
});

test('photos without usable coordinates have no position', () => {
    assert.equal(hasPosition({ latitude: 53.5, longitude: 10 }), true);
    assert.equal(hasPosition({ latitude: null, longitude: null }), false);
    assert.equal(hasPosition({ latitude: 0, longitude: 0 }), false);
    assert.equal(hasPosition({ latitude: 53.5 }), false);
    assert.equal(hasPosition(null), false);
    assert.equal(hasPosition(undefined), false);
});

test('longitudes on a copy of the world are folded back', () => {
    assert.equal(wrapLongitude(10), 10);
    assert.equal(wrapLongitude(370), 10);
    assert.equal(wrapLongitude(-350), 10);
    assert.equal(wrapLongitude(190), -170);
    assert.equal(wrapLongitude(-190), 170);
    assert.equal(wrapLongitude(180), 180);
    assert.equal(wrapLongitude(-180), -180);
    assert.equal(wrapLongitude(540), 180);
    assert.ok(Number.isNaN(wrapLongitude(Infinity)));
});

test('a place on the map is rounded to six digits', () => {
    assert.deepEqual(positionAt(53.56114449, 9.98954951), { latitude: 53.561144, longitude: 9.98955 });
    assert.deepEqual(positionAt(-33.8688197, 151.2092955), { latitude: -33.86882, longitude: 151.209296 });
});

test('a click on a copy of the world lands on the real one', () => {
    assert.deepEqual(positionAt(53.5, 369.99), { latitude: 53.5, longitude: 9.99 });
    assert.deepEqual(positionAt(53.5, -350.01), { latitude: 53.5, longitude: 9.99 });
});

test('latitudes beyond the poles are pulled back', () => {
    assert.deepEqual(positionAt(95, 10), { latitude: 90, longitude: 10 });
    assert.deepEqual(positionAt(-120, 10), { latitude: -90, longitude: 10 });
});

test('a place exactly on the equator or the prime meridian stays a position', () => {
    const greenwich = positionAt(51.4779, 0.0000001);
    assert.deepEqual(greenwich, { latitude: 51.4779, longitude: 0.000001 });
    assert.equal(hasPosition(greenwich), true);

    assert.deepEqual(positionAt(51.4779, -0.0000002), { latitude: 51.4779, longitude: -0.000001 });
    assert.deepEqual(positionAt(0, 36.8), { latitude: 0.000001, longitude: 36.8 });
    assert.deepEqual(positionAt(-0.0000004, 36.8), { latitude: -0.000001, longitude: 36.8 });
    assert.equal(hasPosition(positionAt(0, 0)), true);
});

test('unusable places give no position', () => {
    assert.equal(positionAt(NaN, 10), null);
    assert.equal(positionAt(10, Infinity), null);
    assert.equal(positionAt(undefined, 10), null);
});

test('every rounded place passes the check', () => {
    for (const [lat, lng] of [[89.9999999, 179.9999999], [-89.9999999, -179.9999999], [1e-9, -1e-9], [45, 720.5], [12.3456785, -98.7654325]]) {
        const position = positionAt(lat, lng);
        assert.equal(hasPosition(position), true, `${lat}/${lng}`);
        assert.deepEqual(fromFields(...Object.values(toFields(position))), position, `${lat}/${lng}`);
    }
});

test('fields carry six digits or nothing', () => {
    assert.equal(formatCoord(9.9895), '9.989500');
    assert.equal(formatCoord(-0.000001), '-0.000001');
    assert.equal(formatCoord(null), '');
    assert.equal(formatCoord(NaN), '');
    assert.deepEqual(toFields({ latitude: 53.5611, longitude: 9.9895 }), { latitude: '53.561100', longitude: '9.989500' });
    assert.deepEqual(toFields(null), { latitude: '', longitude: '' });
    assert.deepEqual(toFields({ latitude: 0, longitude: 0 }), { latitude: '', longitude: '' });
    assert.deepEqual(toFields({ latitude: 91, longitude: 10 }), { latitude: '', longitude: '' });
});

test('fields are read as plain decimals only', () => {
    assert.deepEqual(fromFields('53.5611', '9.9895'), { latitude: 53.5611, longitude: 9.9895 });
    assert.deepEqual(fromFields('-33.86882', '151.209296'), { latitude: -33.86882, longitude: 151.209296 });
    assert.equal(fromFields('', ''), null);
    assert.equal(fromFields('53.5', ''), null);
    assert.equal(fromFields('abc', '9.9'), null);
    assert.equal(fromFields('5e1', '9.9'), null);
    assert.equal(fromFields(' 53.5', '9.9'), null);
    assert.equal(fromFields('53,5', '9,9'), null);
    assert.equal(fromFields('91', '9.9'), null);
    assert.equal(fromFields('0', '0'), null);
    assert.equal(fromFields(53.5, 9.9), null);
});

test('positions are compared by what would be saved', () => {
    assert.equal(samePosition(null, null), true);
    assert.equal(samePosition(null, { latitude: 0, longitude: 0 }), true);
    assert.equal(samePosition({ latitude: 53.5, longitude: 10 }, { latitude: 53.5000001, longitude: 10 }), true);
    assert.equal(samePosition({ latitude: 53.5, longitude: 10 }, { latitude: 53.500001, longitude: 10 }), false);
    assert.equal(samePosition({ latitude: 53.5, longitude: 10 }, null), false);
});

test('keyboard steps move equally far in every direction', () => {
    const start = { latitude: 60, longitude: 10 };

    assert.deepEqual(nudge(start, 0, 1, 0.001), { latitude: 60.001, longitude: 10 });
    assert.deepEqual(nudge(start, 0, -1, 0.001), { latitude: 59.999, longitude: 10 });
    // Bei 60° Breite ist ein Laengengrad halb so lang.
    assert.deepEqual(nudge(start, 1, 0, 0.001), { latitude: 60, longitude: 10.002 });
    assert.deepEqual(nudge(start, -1, 0, 0.001), { latitude: 60, longitude: 9.998 });
});

test('keyboard steps stay on the globe and need a position', () => {
    assert.deepEqual(nudge({ latitude: 89.9999, longitude: 10 }, 0, 1, 0.001), { latitude: 90, longitude: 10 });
    assert.equal(nudge({ latitude: 10, longitude: 179.9995 }, 1, 0, 0.001).longitude < -179, true);
    assert.equal(nudge(null, 1, 0, 0.001), null);
});

test('only photos with a changed position are sent', () => {
    const initial = [
        { id: 1, latitude: 53.5611, longitude: 9.9895 },
        { id: 2, latitude: 53.552, longitude: 9.993 },
        { id: 3, latitude: null, longitude: null },
        { id: 4, latitude: null, longitude: null },
        { id: 5, latitude: 53.5, longitude: 10 },
    ];
    const current = [
        { id: 1, latitude: 53.5611, longitude: 9.9895 },
        { id: 2, latitude: 53.56, longitude: 9.99 },
        { id: 3, latitude: 53.57, longitude: 9.98 },
        { id: 4, latitude: null, longitude: null },
        { id: 5, latitude: null, longitude: null },
    ];

    assert.deepEqual(changedPositions(initial, current), [
        { id: 2, latitude: 53.56, longitude: 9.99 },
        { id: 3, latitude: 53.57, longitude: 9.98 },
        { id: 5, latitude: null, longitude: null },
    ]);
    assert.deepEqual(changedPositions(initial, initial), []);
    assert.deepEqual(changedPositions([], []), []);
});

test('a photo moved back to where it was is not sent', () => {
    const initial = [{ id: 7, latitude: 53.56112345678, longitude: 9.98954321 }];

    // Die gespeicherte Position hat mehr Stellen, als die Karte schreibt.
    assert.deepEqual(changedPositions(initial, [{ id: 7, latitude: 53.561123, longitude: 9.989543 }]), []);
    assert.deepEqual(changedPositions(initial, [{ id: 7, latitude: 53.561124, longitude: 9.989543 }]), [
        { id: 7, latitude: 53.561124, longitude: 9.989543 },
    ]);
});

test('what is sent is rounded and never zero', () => {
    const initial = [{ id: 1, latitude: null, longitude: null }, { id: 2, latitude: 0, longitude: 0 }];

    assert.deepEqual(changedPositions(initial, [{ id: 1, latitude: 0.0000004, longitude: 10.123456789 }]), [
        { id: 1, latitude: 0.000001, longitude: 10.123457 },
    ]);
    // 0/0 ist der Platzhalter fuer "keine Position": nichts geaendert.
    assert.deepEqual(changedPositions(initial, [{ id: 2, latitude: null, longitude: null }]), []);
    // Unbrauchbares gilt als "keine Position".
    assert.deepEqual(changedPositions([{ id: 3, latitude: 50, longitude: 8 }], [{ id: 3, latitude: 95, longitude: 8 }]), [
        { id: 3, latitude: null, longitude: null },
    ]);
});

test('unknown, repeated and broken ids are left out', () => {
    const initial = [{ id: 1, latitude: null, longitude: null }];
    const moved = { latitude: 53.5, longitude: 10 };

    assert.deepEqual(changedPositions(initial, [{ id: 9, ...moved }]), []);
    assert.deepEqual(changedPositions(initial, [{ id: '1', ...moved }]), []);
    assert.deepEqual(changedPositions(initial, [{ id: 1.5, ...moved }]), []);
    assert.deepEqual(changedPositions(initial, [{ id: 0, ...moved }]), []);
    assert.deepEqual(changedPositions(initial, [{ id: 1, ...moved }, { id: 1, latitude: 48, longitude: 11 }]), [
        { id: 1, latitude: 53.5, longitude: 10 },
    ]);
});

test('list entries keep their order when they move between lists', () => {
    assert.equal(insertIndex([], 3), 0);
    assert.equal(insertIndex([1, 2, 5], 3), 2);
    assert.equal(insertIndex([4, 5], 3), 0);
    assert.equal(insertIndex([1, 2], 3), 2);
});
