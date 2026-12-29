// Positionen von Fotos: pruefen, runden und in die Formularfelder schreiben.
// Ohne DOM und ohne Karte, damit es sich in Node pruefen laesst.

// Sechs Nachkommastellen sind rund elf Zentimeter.
export const COORD_DIGITS = 6;

const STEP = 10 ** -COORD_DIGITS;

const round = (value) => Number(value.toFixed(COORD_DIGITS));

/**
 * Null und exakt 0 gelten wie auf dem Server als "keine Position": 0/0 ist im
 * Bestand der Platzhalter, und ein Wert von genau 0 bekaeme dort keine Geometrie.
 */
export function isValidPosition(latitude, longitude) {
    return typeof latitude === 'number' && typeof longitude === 'number'
        && Number.isFinite(latitude) && Number.isFinite(longitude)
        && Math.abs(latitude) <= 90 && Math.abs(longitude) <= 180
        && latitude !== 0 && longitude !== 0;
}

export function hasPosition(photo) {
    return !!photo && isValidPosition(photo.latitude, photo.longitude);
}

/**
 * Faltet eine Laenge jenseits von ±180 zurueck. Die Karte wiederholt die Welt
 * nach links und rechts; ein Klick auf eine Kopie liefert etwa 370 statt 10.
 */
export function wrapLongitude(longitude) {
    if (!Number.isFinite(longitude)) {
        return NaN;
    }

    const wrapped = ((longitude + 180) % 360 + 360) % 360 - 180;

    // +180 und -180 sind derselbe Meridian; die Eingabe behaelt ihr Vorzeichen.
    return wrapped === -180 && longitude > 0 ? 180 : wrapped;
}

/**
 * Macht aus einer Stelle auf der Karte eine Position, wie sie gespeichert wird:
 * Laenge zurueckgefaltet, Breite begrenzt, auf sechs Stellen gerundet. Ein Wert,
 * der dabei genau 0 wuerde (Aequator, Nullmeridian), rueckt um eine letzte
 * Stelle zur Seite. Unbrauchbares ergibt null.
 */
export function positionAt(latitude, longitude) {
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
        return null;
    }

    const awayFromZero = (value, original) => (value === 0 ? (original < 0 ? -STEP : STEP) : value);

    const lat = Math.max(-90, Math.min(90, latitude));
    const lng = wrapLongitude(longitude);

    return {
        latitude: awayFromZero(round(lat), lat),
        longitude: awayFromZero(round(lng), lng),
    };
}

/** Der Text eines Formularfelds; leer fuer "keine Position". */
export function formatCoord(value) {
    return typeof value === 'number' && Number.isFinite(value) ? value.toFixed(COORD_DIGITS) : '';
}

/** @returns {{latitude: string, longitude: string}} */
export function toFields(position) {
    return hasPosition(position)
        ? { latitude: formatCoord(position.latitude), longitude: formatCoord(position.longitude) }
        : { latitude: '', longitude: '' };
}

// Nur einfache Dezimalzahlen, wie der Server sie annimmt.
const NUMBER = /^-?(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,15})?$/;

/**
 * Liest die beiden Formularfelder. Leere oder unbrauchbare Felder ergeben null.
 *
 * @returns {{latitude: number, longitude: number}|null}
 */
export function fromFields(latitude, longitude) {
    if (typeof latitude !== 'string' || typeof longitude !== 'string' || !NUMBER.test(latitude) || !NUMBER.test(longitude)) {
        return null;
    }

    const position = { latitude: Number(latitude), longitude: Number(longitude) };

    return hasPosition(position) ? position : null;
}

/** Ob zwei Positionen dasselbe speichern wuerden; null steht fuer "keine". */
export function samePosition(a, b) {
    const one = toFields(a);
    const other = toFields(b);

    return one.latitude === other.latitude && one.longitude === other.longitude;
}

/**
 * Verschiebt eine Position um Schritte der Tastatur. `step` ist die Breite
 * eines Schritts in Grad; nach Osten und Westen wird sie mit der Breite
 * gestreckt, damit ein Schritt in jede Richtung gleich weit fuehrt.
 */
export function nudge(position, dx, dy, step) {
    if (!hasPosition(position)) {
        return null;
    }

    const stretch = Math.max(0.01, Math.cos((position.latitude * Math.PI) / 180));

    return positionAt(position.latitude + dy * step, position.longitude + (dx * step) / stretch);
}

/**
 * Was beim Verorten mehrerer Fotos gespeichert wird: nur die Fotos, deren
 * Position sich geaendert hat, in der Form, die der Server annimmt. Ein Foto
 * ohne Position traegt zweimal null.
 *
 * @param {Array<{id: number, latitude: ?number, longitude: ?number}>} initial
 * @param {Array<{id: number, latitude: ?number, longitude: ?number}>} current
 * @returns {Array<{id: number, latitude: ?number, longitude: ?number}>}
 */
export function changedPositions(initial, current) {
    const before = new Map(initial.map((photo) => [photo.id, photo]));
    const seen = new Set();
    const changed = [];

    for (const photo of current) {
        if (!Number.isSafeInteger(photo.id) || photo.id <= 0 || seen.has(photo.id) || !before.has(photo.id)) {
            continue;
        }

        seen.add(photo.id);

        if (samePosition(before.get(photo.id), photo)) {
            continue;
        }

        // Ueber positionAt(), damit nie eine 0 und nie mehr als sechs Stellen hinausgehen.
        const position = hasPosition(photo) ? positionAt(photo.latitude, photo.longitude) : null;

        changed.push({
            id: photo.id,
            latitude: position ? position.latitude : null,
            longitude: position ? position.longitude : null,
        });
    }

    return changed;
}

/**
 * Wo ein Eintrag in einer nach Reihenfolge sortierten Liste einzufuegen ist:
 * der Index des ersten Eintrags mit groesserer Ordnungszahl, sonst die Laenge.
 */
export function insertIndex(orders, order) {
    const index = orders.findIndex((other) => other > order);

    return index === -1 ? orders.length : index;
}
