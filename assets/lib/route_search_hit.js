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

/**
 * Der Ausschnitt, den die Karte fuer einen Treffer zeigt: seine Grenzen oder, ohne
 * Grenzen, der Ort selbst. Beides wird eingepasst (fitBounds mit dem Rand neben dem
 * Bedienfeld), nie nur zentriert — die Mitte der Karte kann unter dem Bedienfeld
 * liegen, und der Treffer ist ein Punkt zum Anklicken.
 *
 * @param {{place: [number, number], box: [[number, number], [number, number]]|null}} hit
 * @param {number} zoom die Zoomstufe der Karte; fuer einen Ort ohne Grenzen wird nie herausgezoomt
 * @returns {{bounds: [[number, number], [number, number]], maxZoom: number}}
 */
export function hitFrame(hit, zoom) {
    if (hit.box) {
        return { bounds: hit.box, maxZoom: BOX_MAX_ZOOM };
    }

    return { bounds: [hit.place, hit.place], maxZoom: Math.max(Number.isFinite(zoom) ? zoom : 0, PLACE_MIN_ZOOM) };
}

const BOX_MAX_ZOOM = 16;
const PLACE_MIN_ZOOM = 15;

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
