// Was der Routeneditor aus einem Treffer der Ortssuche liest. Das Ereignis
// `geocoding-result` kommt von der Suche auf Enter und Knopf (Nominatim) und von
// einem gewaehlten Vorschlag (place_suggest_controller.js); beide nennen Breite
// und Laenge als Text oder Zahl und wahlweise die Grenzen des Orts.
//
// Ohne Dokument und ohne Leaflet, damit es sich pruefen laesst
// (tests/js/route_search_hit.test.mjs).

/**
 * Liest ein geocoding-result: der Ort und, wenn vorhanden, die Grenzen.
 *
 * @param {{lat?: string|number, lon?: string|number, boundingbox?: Array<string|number>}|null|undefined} detail
 * @returns {{place: [number, number], box: [[number, number], [number, number]]|null}|null}
 *          `box` ist [[Sued, West], [Nord, Ost]]; null, wenn der Treffer keinen brauchbaren Ort nennt
 */
export function searchHit(detail) {
    const latitude = toNumber(detail?.lat);
    const longitude = toNumber(detail?.lon);

    // 0/0 ist kein Ort, sondern der Platzhalter fuer „unbekannt“.
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)
        || Math.abs(latitude) > 90 || Math.abs(longitude) > 180
        || (0 === latitude && 0 === longitude)) {
        return null;
    }

    return { place: [latitude, longitude], box: toBox(detail.boundingbox) };
}

// Nominatim nennt die Grenzen als [Sued, Nord, West, Ost].
function toBox(boundingbox) {
    if (!Array.isArray(boundingbox) || 4 !== boundingbox.length) {
        return null;
    }

    const [south, north, west, east] = boundingbox.map(toNumber);

    if (![south, north, west, east].every(Number.isFinite)) {
        return null;
    }

    return [[south, west], [north, east]];
}

function toNumber(value) {
    if ('number' === typeof value) {
        return value;
    }

    return 'string' === typeof value && '' !== value.trim() ? Number(value) : NaN;
}
