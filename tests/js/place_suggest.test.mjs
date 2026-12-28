import test from 'node:test';
import assert from 'node:assert/strict';

import {
    DEBOUNCE_MS,
    LatestRequest,
    MAX_PLACES,
    OUTAGE_PAUSE_MS,
    enterPicks,
    SuggestGate,
    buildRequest,
    moveActive,
    normalizeQuery,
    parsePlaces,
    toGeocodingResult,
} from '../../assets/lib/place_suggest.js';

test('gefragt wird ab drei Zeichen, getrimmt und mit einfachen Leerzeichen', () => {
    assert.equal(normalizeQuery('Go'), null);
    assert.equal(normalizeQuery('  Go  '), null);
    assert.equal(normalizeQuery('Gos'), 'Gos');
    assert.equal(normalizeQuery('  Lüneburg   Am\tSande '), 'Lüneburg Am Sande');
    assert.equal(normalizeQuery('Öhr'), 'Öhr');
    assert.equal(normalizeQuery('a'.repeat(100)), 'a'.repeat(100));
    assert.equal(normalizeQuery('a'.repeat(101)), null);
    assert.equal(normalizeQuery(null), null);
    assert.equal(normalizeQuery(undefined), null);
    assert.equal(normalizeQuery(123), null);
    assert.equal(DEBOUNCE_MS, 250);
});

test('die Kartenmitte geht nur gerundet mit, eine unbrauchbare gar nicht', () => {
    assert.deepEqual(buildRequest('Goslar', { lat: 51.906123, lon: 10.428765 }), { q: 'Goslar', lat: 51.91, lon: 10.43 });
    assert.deepEqual(buildRequest('Goslar', { lat: -33.8688, lon: -70.6693 }), { q: 'Goslar', lat: -33.87, lon: -70.67 });
    assert.deepEqual(buildRequest('Goslar', {}), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', null), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', undefined), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', { lat: 51.9 }), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', { lat: null, lon: null }), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', { lat: 0, lon: 0 }), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', { lat: 95, lon: 10 }), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', { lat: NaN, lon: 10 }), { q: 'Goslar' });
    assert.deepEqual(buildRequest('Goslar', { lat: 'x', lon: 'y' }), { q: 'Goslar' });
    // Nichts außer q, lat und lon verlässt die Seite.
    assert.deepEqual(Object.keys(buildRequest('Goslar', { lat: 51.9, lon: 10.4, zoom: 12, name: 'x' })), ['q', 'lat', 'lon']);
});

test('die Antwort des Servers wird geprüft übernommen', () => {
    const places = parsePlaces({ places: [
        { label: 'Goslar', detail: 'Landkreis Goslar, Deutschland', lat: 51.905994, lon: 10.426628, bounds: [51.843985, 52.005995, 10.3159, 10.65119] },
        { label: 'Goslar', detail: '', lat: 51.911729, lon: 10.420725 },
        { label: 'ohne Zeile', lat: 51.9, lon: 10.4 },
        { label: '', lat: 51.9, lon: 10.4 },
        { label: 'Text statt Zahl', lat: '51.9', lon: '10.4' },
        { label: 'Null-Insel', lat: 0, lon: 0 },
        { label: 'außerhalb', lat: 91, lon: 10 },
        { detail: 'ohne Namen', lat: 51.9, lon: 10.4 },
        null,
        'Goslar',
        { label: 'verdrehte Fläche', detail: '', lat: 51.9, lon: 10.4, bounds: [52, 51, 10, 11] },
        { label: 'Fläche als Text', detail: '', lat: 51.9, lon: 10.4, bounds: ['51', '52', '10', '11'] },
    ] });

    assert.deepEqual(places, [
        { label: 'Goslar', detail: 'Landkreis Goslar, Deutschland', lat: 51.905994, lon: 10.426628, bounds: [51.843985, 52.005995, 10.3159, 10.65119] },
        { label: 'Goslar', detail: '', lat: 51.911729, lon: 10.420725 },
        { label: 'ohne Zeile', detail: '', lat: 51.9, lon: 10.4 },
        { label: 'verdrehte Fläche', detail: '', lat: 51.9, lon: 10.4 },
        { label: 'Fläche als Text', detail: '', lat: 51.9, lon: 10.4 },
    ]);
});

test('aus Unsinn wird eine leere Liste, und mehr als fünf werden es nie', () => {
    for (const payload of [null, undefined, '', 'kaputt', 5, [], {}, { places: null }, { places: 'x' }, { places: { a: 1 } }]) {
        assert.deepEqual(parsePlaces(payload), []);
    }

    const many = Array.from({ length: 20 }, (_, i) => ({ label: `Ort ${i}`, detail: '', lat: 51 + i / 100, lon: 10 }));
    const places = parsePlaces({ places: many });

    assert.equal(places.length, MAX_PLACES);
    assert.equal(places[4].label, 'Ort 4');
    assert.equal(parsePlaces({ places: [{ label: 'x'.repeat(5000), detail: 'y'.repeat(5000), lat: 51, lon: 10 }] })[0].label.length, 200);
});

test('eine Auswahl sieht für die Karte aus wie ein Treffer von Nominatim', () => {
    // route_editor_controller.js liest lat, lon und boundingbox per parseFloat, [Süd, Nord, West, Ost].
    const detail = toGeocodingResult({ label: 'Goslar', detail: 'Landkreis Goslar, Deutschland', lat: 51.905994, lon: 10.426628, bounds: [51.843985, 52.005995, 10.3159, 10.65119] });

    assert.deepEqual(detail, {
        lat: '51.905994',
        lon: '10.426628',
        display_name: 'Goslar, Landkreis Goslar, Deutschland',
        boundingbox: ['51.843985', '52.005995', '10.3159', '10.65119'],
    });
    assert.equal(parseFloat(detail.lat), 51.905994);
    assert.deepEqual(detail.boundingbox.map(parseFloat), [51.843985, 52.005995, 10.3159, 10.65119]);

    // Ohne Ausdehnung fehlt boundingbox: Die Karte nimmt dann ihren festen Zoom.
    const point = toGeocodingResult({ label: 'Am Sande 1', detail: '', lat: 53.2476, lon: 10.4109 });
    assert.deepEqual(point, { lat: '53.2476', lon: '10.4109', display_name: 'Am Sande 1' });
    assert.equal('boundingbox' in point, false);
});

test('die Pfeiltasten laufen rundherum, mit der Eingabe als Station', () => {
    assert.equal(moveActive(-1, 3, 1), 0);
    assert.equal(moveActive(0, 3, 1), 1);
    assert.equal(moveActive(2, 3, 1), -1);
    assert.equal(moveActive(-1, 3, -1), 2);
    assert.equal(moveActive(2, 3, -1), 1);
    assert.equal(moveActive(0, 3, -1), -1);
    assert.equal(moveActive(-1, 1, 1), 0);
    assert.equal(moveActive(0, 1, 1), -1);
    assert.equal(moveActive(-1, 0, 1), -1);
    assert.equal(moveActive(3, 0, -1), -1);
});

test('es zählt nur die jüngste Anfrage', () => {
    const latest = new LatestRequest();

    const first = latest.begin();
    assert.equal(latest.isCurrent(first), true);
    assert.equal(first.signal.aborted, false);

    const second = latest.begin();
    assert.equal(first.signal.aborted, true, 'Die neue Anfrage bricht die laufende ab.');
    assert.equal(latest.isCurrent(first), false, 'Eine veraltete Antwort gilt nicht mehr.');
    assert.equal(latest.isCurrent(second), true);
    assert.equal(second.signal.aborted, false);

    latest.cancel();
    assert.equal(second.signal.aborted, true);
    assert.equal(latest.isCurrent(second), false);

    // Abbrechen ohne laufende Anfrage ist harmlos.
    latest.cancel();
    const third = latest.begin();
    assert.equal(latest.isCurrent(third), true);
});

test('eine überholte Antwort wird verworfen, auch wenn sie später eintrifft', async () => {
    const latest = new LatestRequest();
    const shown = [];

    const ask = async (text, delay) => {
        const ticket = latest.begin();
        await new Promise((resolve) => setTimeout(resolve, delay));

        if (latest.isCurrent(ticket)) {
            shown.push(text);
        }
    };

    await Promise.all([ask('Gos', 30), ask('Gosl', 5)]);

    assert.deepEqual(shown, ['Gosl']);
});

test('nach 429 wird bis zum genannten Zeitpunkt nicht gefragt', () => {
    const gate = new SuggestGate();
    const now = 1_000_000;

    assert.equal(gate.allows(now), true);

    gate.failed(429, 7, now);
    assert.equal(gate.allows(now + 6999), false);
    assert.equal(gate.allows(now + 7000), true);

    // Ohne brauchbare Angabe fünf Sekunden, und nie länger als fünf Minuten.
    const vague = new SuggestGate();
    vague.failed(429, NaN, now);
    assert.equal(vague.allows(now + 4999), false);
    assert.equal(vague.allows(now + 5000), true);

    const long = new SuggestGate();
    long.failed(429, 86400, now);
    assert.equal(long.allows(now + 299_999), false);
    assert.equal(long.allows(now + 300_000), true);

    // Eine kürzere Angabe verkürzt eine laufende Pause nicht.
    long.failed(429, 1, now);
    assert.equal(long.allows(now + 1000), false);

    // Die Drossel ist kein Ausfall.
    for (let i = 0; i < 10; ++i) {
        gate.failed(429, 1, now);
    }

    assert.equal(gate.allows(now + 7000), true);
});

test('Flächen über die Datumsgrenze kommen ohne Ausdehnung an', () => {
    const places = parsePlaces({ places: [
        { label: 'Fidschi', detail: '', lat: -18.12, lon: 179.01, bounds: [-21.94, -12.26, -180, 180] },
        { label: 'Zu breit', detail: '', lat: 1, lon: 1, bounds: [-10, 10, -90.5, 90] },
        { label: 'Kanada', detail: '', lat: 61.07, lon: -107.99, bounds: [41.68, 83.63, -141, -52.32] },
    ] });

    assert.equal(places.length, 3);
    assert.equal(places[0].bounds, undefined);
    assert.equal(places[1].bounds, undefined);
    assert.deepEqual(places[2].bounds, [41.68, 83.63, -141, -52.32]);
    assert.equal('boundingbox' in toGeocodingResult(places[0]), false);
});

test('Enter übernimmt nur, was die Pfeiltasten markiert haben', () => {
    assert.equal(enterPicks(true, 1, true), true);
    assert.equal(enterPicks(true, 0, true), true);
    // Von der Maus nur gestreift: Enter sucht den getippten Text.
    assert.equal(enterPicks(true, 1, false), false);
    assert.equal(enterPicks(true, 1, undefined), false);
    assert.equal(enterPicks(true, -1, true), false);
    assert.equal(enterPicks(false, 1, true), false);
});

test('nach drei Ausfällen in Folge ruht das Fragen eine Weile und kommt von selbst zurück', () => {
    const gate = new SuggestGate();

    gate.failed(503, NaN, 0);
    gate.failed(0, NaN, 0);
    assert.equal(gate.allows(0), true);

    // Ein Erfolg dazwischen zählt neu.
    gate.succeeded();
    gate.failed(503, NaN, 0);
    gate.failed(500, NaN, 0);
    assert.equal(gate.allows(0), true);

    gate.failed(403, NaN, 1000);
    assert.equal(gate.allows(1000), false);
    assert.equal(gate.allows(1000 + OUTAGE_PAUSE_MS - 1), false);
    assert.equal(gate.allows(1000 + OUTAGE_PAUSE_MS), true);

    // Ein Versuch nach der Pause: Scheitert er, ruht es gleich wieder.
    const later = 1000 + OUTAGE_PAUSE_MS;
    gate.failed(503, NaN, later);
    assert.equal(gate.allows(later), false);
    assert.equal(gate.allows(later + OUTAGE_PAUSE_MS), true);

    // Gelingt er, zählt es wieder von vorn.
    gate.succeeded();
    gate.failed(503, NaN, later + OUTAGE_PAUSE_MS);
    gate.failed(503, NaN, later + OUTAGE_PAUSE_MS);
    assert.equal(gate.allows(later + OUTAGE_PAUSE_MS), true);

    // Eine Drossel während der Pause verkürzt sie nicht.
    const paused = new SuggestGate();
    paused.failed(503, NaN, 0);
    paused.failed(503, NaN, 0);
    paused.failed(503, NaN, 0);
    paused.failed(429, 1, 0);
    assert.equal(paused.allows(1000), false);
    assert.equal(paused.allows(OUTAGE_PAUSE_MS), true);

    // 400 heißt nur: Diese Eingabe taugt nicht.
    const other = new SuggestGate();

    for (let i = 0; i < 10; ++i) {
        other.failed(400, NaN, 0);
    }

    assert.equal(other.allows(0), true);
});
